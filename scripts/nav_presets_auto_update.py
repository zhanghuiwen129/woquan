#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
导航预设数据自动维护（源头自动更新）

职责：
  1. 从 Gitee raw 拉取当前预设作为基线（源头文件的唯一真相）
  2. 从生产站公开 API 分页拉取已上架的用户站点（source=user），并入预设
     —— 用户申请发生在生产站，本机库看不到，必须走公开 API
  3. 对全部 URL 做保守死链探测：只有连续 3 次明确返回 404/410 才移除；
     网络超时/DNS/连接拒绝一律不计数（国内访问国外站点常超时，避免误杀）
  4. 生成新预设（version=当天日期），写入 data/nav-presets.json 工作副本
  5. 仅当内容（忽略 version）实质变化时，用独立 Git 索引推送到 Gitee 公开库，
     不动本地工作区和 master

安全约束：
  - 用户站点绝不覆盖已有预设站点（按 url 去重）
  - 死链移除有数量下限保护（剩余 >= 原数量 60%），防止一次性删空
  - 推送失败不影响任何本地状态
  - --dry-run 只检测/生成/出报告，不推送

用法：
  python scripts/nav_presets_auto_update.py                # 正常：检测 + 生成 + 有变化则推送
  python scripts/nav_presets_auto_update.py --dry-run      # 演练：不推送
  python scripts/nav_presets_auto_update.py --skip-dead-check  # 跳过死链探测（快）
"""
from __future__ import annotations

import argparse
import hashlib
import json
import math
import os
import re
import subprocess
import sys
import tempfile
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import date, datetime
from pathlib import Path

# ---------------------------------------------------------------- 配置
REPO = Path(__file__).resolve().parent.parent
PRESET_FILE = REPO / "data" / "nav-presets.json"
STATE_FILE = REPO / "tmp" / "nav_presets_state.json"
REPORT_FILE = REPO / "tmp" / "nav_presets_report.json"

PRESET_URL = "https://gitee.com/aiwoquan/woquan/raw/master/data/nav-presets.json"
SITE_API = "https://woquan.top/api/index.php/nav/sites"
CATEGORY_API = "https://woquan.top/api/index.php/nav/categories"
GIT_REMOTE = "origin"
GIT_BRANCH = "master"

UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/124.0 Safari/537.36")
HTTP_TIMEOUT = 10
DEAD_FAIL_THRESHOLD = 3      # 连续 3 次明确 404/410 才移除
MIN_SITE_RATIO = 0.6         # 移除后剩余不得少于原数量的 60%
MAX_WORKERS = 8


# ---------------------------------------------------------------- HTTP
def http_get(url: str, timeout: int = HTTP_TIMEOUT) -> tuple[int, bytes]:
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept": "*/*"})
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        body = resp.read()
        return resp.status, body


def fetch_json(url: str) -> dict:
    _, body = http_get(url)
    data = json.loads(body.decode("utf-8", "replace"))
    if isinstance(data, dict) and "code" in data and data["code"] not in (0, 200):
        raise RuntimeError(f"API 业务错误 code={data['code']} msg={data.get('message')}")
    return data


def validate_preset(preset: dict) -> None:
    cats = preset.get("categories")
    sites = preset.get("sites")
    if not isinstance(cats, list) or not isinstance(sites, list) or not cats or not sites:
        raise RuntimeError("预设格式错误：categories/sites 必须为非空数组")
    if len(sites) > 2000 or len(cats) > 200:
        raise RuntimeError("预设数据超出合理规模，拒绝处理")
    for s in sites:
        if not isinstance(s, dict):
            raise RuntimeError("预设存在非对象站点")
        url = str(s.get("url") or "").strip()
        if not re.match(r"^https?://", url, re.I):
            raise RuntimeError(f"预设站点 URL 非法：{url[:80]}")


# ---------------------------------------------------------------- 数据源
def fetch_preset() -> dict:
    preset = fetch_json(PRESET_URL)
    validate_preset(preset)
    return preset


def fetch_production_user_sites() -> list[dict]:
    """从生产站公开 API 拉取已上架的用户站点，映射为预设格式。"""
    cat_data = fetch_json(CATEGORY_API)
    cat_rows = cat_data.get("data") or []
    cat_map = {int(c["id"]): str(c["name"]) for c in cat_rows
               if c.get("id") and c.get("name")}

    result: list[dict] = []
    page = 1
    while True:
        payload = fetch_json(f"{SITE_API}?page={page}&limit=50").get("data") or {}
        rows = payload.get("list") or []
        pg = payload.get("pagination") or {}
        for r in rows:
            if str(r.get("source") or "user") != "user":
                continue
            if int(r.get("status") or 0) != 1:
                continue
            cname = cat_map.get(int(r.get("category_id") or 0))
            if not cname:
                continue
            result.append({
                "category": cname,
                "name": str(r.get("name") or "").strip(),
                "url": str(r.get("url") or "").strip(),
                "description": str(r.get("description") or ""),
                "price": str(r.get("price") or ""),
                "free_tier": str(r.get("free_tier") or ""),
                "best_for": str(r.get("best_for") or ""),
                "not_for": str(r.get("not_for") or ""),
                "sort_order": int(r.get("sort_order") or 0),
            })
        pages = int(pg.get("pages") or 1)
        if page >= pages or not rows:
            break
        page += 1
    return result


def merge_sites(base_sites: list[dict], user_sites: list[dict]) -> tuple[list[dict], int, int]:
    by_url: dict[str, dict] = {}
    for s in base_sites:
        u = str(s.get("url") or "").strip()
        if u:
            by_url[u] = dict(s)
    added = duplicate = 0
    for s in user_sites:
        u = str(s.get("url") or "").strip()
        if not u:
            continue
        if u in by_url:
            duplicate += 1
            continue  # 预设已有，用户站点不覆盖
        by_url[u] = {k: v for k, v in s.items() if not k.startswith("_")}
        added += 1
    return list(by_url.values()), added, duplicate


# ---------------------------------------------------------------- 死链探测
def probe_url(url: str) -> tuple[str, str]:
    try:
        code, _ = http_get(url)
    except urllib.error.HTTPError as e:
        code = e.code
    except Exception as e:
        return "unreachable", type(e).__name__
    if code in (404, 410):
        return "dead", str(code)
    # 403/405/429/401/5xx/2xx/3xx 一律视为存活（反爬、限流、临时故障都不算死）
    return "alive", str(code)


def check_dead_links(sites: list[dict], state: dict, enabled: bool) -> tuple[list[str], dict]:
    stats = {"checked": 0, "alive": 0, "dead": 0, "unreachable": 0}
    if not enabled:
        return [], stats

    urls = [str(s.get("url") or "").strip() for s in sites
            if str(s.get("url") or "").strip().startswith(("http://", "https://"))]
    stats["checked"] = len(urls)
    verdicts: dict[str, tuple[str, str]] = {}
    with ThreadPoolExecutor(max_workers=MAX_WORKERS) as ex:
        futures = {ex.submit(probe_url, u): u for u in urls}
        for fut in as_completed(futures):
            u = futures[fut]
            try:
                verdicts[u] = fut.result()
            except Exception as e:
                verdicts[u] = ("unreachable", type(e).__name__)

    today = date.today().isoformat()
    for u, (verdict, detail) in verdicts.items():
        stats[verdict] = stats.get(verdict, 0) + 1
        st = state.setdefault(u, {"fails": 0, "last_ok": None, "last_status": None})
        st["last_status"] = f"{verdict}:{detail}@{today}"
        if verdict == "alive":
            st["fails"] = 0
            st["last_ok"] = today
        elif verdict == "dead":
            st["fails"] = int(st.get("fails", 0)) + 1
        # unreachable 不动 fails：本地网络问题不应导致站点被移除

    candidates = [str(s.get("url")) for s in sites
                  if int(state.get(str(s.get("url") or ""), {}).get("fails", 0)) >= DEAD_FAIL_THRESHOLD]
    floor = math.ceil(len(sites) * MIN_SITE_RATIO)
    if len(sites) - len(candidates) < floor:
        candidates = []  # 数量下限保护：本次不移除任何站点
    return candidates, stats


# ---------------------------------------------------------------- 状态 / 报告
def load_state() -> dict:
    try:
        return json.loads(STATE_FILE.read_text(encoding="utf-8"))
    except Exception:
        return {}


def save_state(state: dict) -> None:
    STATE_FILE.parent.mkdir(parents=True, exist_ok=True)
    STATE_FILE.write_text(json.dumps(state, ensure_ascii=False, indent=2), encoding="utf-8")


def save_report(report: dict) -> None:
    REPORT_FILE.parent.mkdir(parents=True, exist_ok=True)
    REPORT_FILE.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")


def content_hash(preset: dict) -> str:
    stable = {k: v for k, v in preset.items() if k != "version"}
    return hashlib.sha256(
        json.dumps(stable, ensure_ascii=False, sort_keys=True).encode("utf-8")
    ).hexdigest()


# ---------------------------------------------------------------- Git 推送
def git(*args: str, env: dict | None = None, check: bool = True) -> str:
    full_env = os.environ.copy()
    if env:
        full_env.update(env)
    r = subprocess.run(["git", *args], cwd=str(REPO), env=full_env,
                       capture_output=True, text=True, encoding="utf-8", errors="replace")
    if check and r.returncode != 0:
        raise RuntimeError(f"git {' '.join(args)} 失败: {(r.stderr or r.stdout).strip()[:400]}")
    return (r.stdout or "").strip()


def push_preset_to_gitee() -> str:
    """独立索引基于远程 HEAD 构造仅含 data/nav-presets.json 的提交并推送。"""
    git("fetch", GIT_REMOTE, GIT_BRANCH)
    base = git("rev-parse", "FETCH_HEAD")
    fd, idx_path = tempfile.mkstemp(prefix="navpreset-", suffix=".index")
    os.close(fd)
    try:
        env = {"GIT_INDEX_FILE": idx_path}
        git("read-tree", base, env=env)
        git("add", "--", "data/nav-presets.json", env=env)
        tree = git("write-tree", env=env)
        msg = f"auto: update nav presets {date.today().isoformat()}"
        bot = {"GIT_AUTHOR_NAME": "woquan-bot", "GIT_AUTHOR_EMAIL": "bot@woquan.top",
               "GIT_COMMITTER_NAME": "woquan-bot", "GIT_COMMITTER_EMAIL": "bot@woquan.top"}
        commit = git("-c", "user.name=woquan-bot", "-c", "user.email=bot@woquan.top",
                     "commit-tree", tree, "-p", base, "-m", msg, env={**env, **bot})
        git("push", GIT_REMOTE, f"{commit}:refs/heads/{GIT_BRANCH}")
        return commit[:8]
    finally:
        try:
            os.unlink(idx_path)
        except OSError:
            pass


# ---------------------------------------------------------------- 主流程
def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true", help="只检测/生成/出报告，不推送")
    ap.add_argument("--skip-dead-check", action="store_true", help="跳过死链探测（更快）")
    args = ap.parse_args()

    report: dict = {
        "run_at": datetime.now().isoformat(timespec="seconds"),
        "dry_run": args.dry_run,
    }

    base = fetch_preset()
    report["base_version"] = base.get("version")
    report["base_sites"] = len(base["sites"])

    try:
        user_sites = fetch_production_user_sites()
        report["production_user_sites"] = len(user_sites)
    except Exception as e:
        user_sites = []
        report["production_user_sites_error"] = str(e)[:200]

    merged, added, duplicate = merge_sites(base["sites"], user_sites)
    report["merged_added"] = added
    report["merged_duplicate"] = duplicate

    state = load_state()
    removed, dead_stats = check_dead_links(merged, state, not args.skip_dead_check)
    report["dead_check"] = dead_stats
    report["removed_dead"] = removed
    if removed:
        removed_set = set(removed)
        merged = [s for s in merged if str(s.get("url")) not in removed_set]
        for u in removed:
            state.pop(u, None)
    save_state(state)

    new_preset = {
        "version": date.today().isoformat(),
        "categories": base["categories"],
        "sites": merged,
    }
    changed = content_hash(new_preset) != content_hash(base)
    report["changed"] = changed
    report["new_version"] = new_preset["version"]
    report["new_sites"] = len(merged)

    PRESET_FILE.parent.mkdir(parents=True, exist_ok=True)
    PRESET_FILE.write_text(
        json.dumps(new_preset, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )

    if not changed:
        report["push_skipped"] = "内容无实质变化"
    elif args.dry_run:
        report["push_skipped"] = "dry-run 模式"
    else:
        try:
            report["pushed_commit"] = push_preset_to_gitee()
        except Exception as e:
            report["push_error"] = str(e)[:300]

    save_report(report)
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if not report.get("push_error") else 1


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception as e:
        print(json.dumps({"fatal": str(e)[:400]}, ensure_ascii=False, indent=2), file=sys.stderr)
        sys.exit(2)
