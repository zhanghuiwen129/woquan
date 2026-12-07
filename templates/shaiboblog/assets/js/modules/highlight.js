/**
 * 轻量代码高亮（零依赖，纯 JS）。
 * 设计约束：
 * - 不含 \p{...} Unicode 属性正则，App 端 webview 不会白屏；
 * - 只处理 <pre><code> 内部已转义的纯文本，输出 span 包裹，绝不引入原始 HTML；
 * - 未识别语言退回纯文本，不做任何语义猜测。
 *
 * 用法：highlightCodeBlocks(htmlString) -> htmlString
 */

const KEYWORDS = {
    js: 'const let var function return if else for while do switch case break continue new class extends super this typeof instanceof async await try catch finally throw import export from default yield delete in of null undefined true false',
    javascript: 'const let var function return if else for while do switch case break continue new class extends super this typeof instanceof async await try catch finally throw import export from default yield delete in of null undefined true false',
    ts: 'const let var function return if else for while interface type enum class extends implements public private protected readonly async await import export from default null undefined true false',
    typescript: 'const let var function return if else for while interface type enum class extends implements public private protected readonly async await import export from default null undefined true false',
    php: 'function return if else elseif for foreach while do switch case break continue new class extends public private protected static const echo print include require namespace use try catch throw finally true false null as function',
    python: 'def return if elif else for while in class import from as with try except finally raise lambda pass break continue global nonlocal yield True False None and or not is',
    java: 'public private protected class interface extends implements new return if else for while do switch case break continue static final void int long double float boolean char String null true false try catch throw package import',
    go: 'func return if else for range var const type struct interface map chan go defer select case default package import nil true false break continue',
    rust: 'fn let mut return if else for while loop match struct enum impl trait use pub mod const static self Self true false Some None Ok Err',
    sql: 'SELECT FROM WHERE INSERT INTO VALUES UPDATE SET DELETE CREATE TABLE DROP ALTER JOIN ON AS AND OR NOT NULL ORDER BY GROUP HAVING LIMIT DISTINCT COUNT SUM AVG',
    css: 'important media supports keyframes import charset',
    html: '',
    json: 'true false null',
    bash: 'if then else elif fi for do done while case esac function return echo export local cd set exit',
    shell: 'if then else elif fi for do done while case esac function return echo export local cd set exit',
};

function escapeRe(s) {
    return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/** 把一段已转义的代码文本切成带 class 的 span；输入绝不含真实标签 */
function highlightText(text, lang) {
    const kw = KEYWORDS[lang] || '';
    // 已转义文本：&lt; &gt; &amp; &quot; 都是实体，不会形成标签。
    // 依次匹配：注释 → 字符串 → 数字 → 关键字 → 函数名。
    const patterns = [
        { cls: 'hl-com', re: /(\/\/[^\n]*|#[^\n]*|\/\*[\s\S]*?\*\/|--[^\n]*)/g },
        { cls: 'hl-str', re: /("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|`(?:\\.|[^`\\])*`)/g },
        { cls: 'hl-num', re: /\b(\d+(?:\.\d+)?)\b/g },
    ];
    if (kw) {
        patterns.push({ cls: 'hl-kw', re: new RegExp('\\b(' + kw.trim().split(/\s+/).map(escapeRe).join('|') + ')\\b', 'g') });
    }
    patterns.push({ cls: 'hl-fn', re: /\b([A-Za-z_$][\w$]*)(?=\s*\()/g });

    // 用占位符逐层替换，避免前一层 span 被后一层正则再次命中
    const slots = [];
    let out = text;
    patterns.forEach(({ cls, re }, idx) => {
        out = out.replace(re, (m) => {
            const token = `<span class="${cls}">${m}</span>`;
            const key = `\u0000${idx}_${slots.length}\u0000`;
            slots.push({ key, token });
            return key;
        });
    });
    slots.forEach(({ key, token }) => { out = out.split(key).join(token); });
    return out;
}

/** 对 renderMarkdown 产出的 HTML 中所有 <pre><code class="language-xxx"> 着色 */
export function highlightCodeBlocks(html) {
    if (!html || html.indexOf('<pre') === -1) return html;
    return String(html).replace(
        /<pre><code(?:\s+class="language-([^"]+)")?>([\s\S]*?)<\/code><\/pre>/g,
        (whole, lang, body) => {
            const l = (lang || '').toLowerCase();
            // 未登记语言不做着色，原样返回
            if (!Object.prototype.hasOwnProperty.call(KEYWORDS, l)) return whole;
            const colored = highlightText(body, l);
            return `<pre class="hl-block" data-lang="${l}"><code class="language-${l}">${colored}</code></pre>`;
        }
    );
}
