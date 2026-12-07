<?php
/**
 * 搜索契约行为测试（2026-12-07 搜索专项 A0/T7）
 *
 * 覆盖：空 scope 恒 posts（防串味）、未知 scope 回退、landing 声明、provider 契约。
 * 使用 SQLite 内存库，无需外部依赖。
 */

declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\PostSearchProvider;
use Hublog\Core\SearchProviderInterface;
use Hublog\Core\ThemeSearchRegistry;

final class SearchProviderContractBehaviorTest extends BehaviorTestCase
{
    public function testEmptyScopeAlwaysReturnsPostProvider(): void
    {
        // 即使当前主题是导航主题，空 scope 也必须返回 posts provider（防串味）
        $p = ThemeSearchRegistry::resolve('daohangzhuti', '');
        $this->assertInstanceOf(PostSearchProvider::class, $p);
        $this->assertInstanceOf(SearchProviderInterface::class, $p);
    }

    public function testUnknownScopeFallsBackToPostProvider(): void
    {
        $p = ThemeSearchRegistry::resolve('daohangzhuti', 'not_exist_scope');
        $this->assertInstanceOf(PostSearchProvider::class, $p);
    }

    public function testNavLandingDeclared(): void
    {
        $this->assertSame('/sites', ThemeSearchRegistry::landing('daohangzhuti'));
        // 社区主题未声明 landing
        $this->assertSame('', ThemeSearchRegistry::landing('moments'));
    }

    public function testEmptyQueryReturnsZeroWithoutInstantiatingNavProvider(): void
    {
        $p = new PostSearchProvider();
        $out = $p->search('', 1, 20, ['uid' => 0]);
        $this->assertSame(0, $out['total']);
        $this->assertSame([], $out['items']);
    }

    public function testPostProviderCapabilities(): void
    {
        $caps = (new PostSearchProvider())->capabilities();
        $this->assertFalse($caps['pinyin']);
        $this->assertFalse($caps['suggest']);
    }
}
