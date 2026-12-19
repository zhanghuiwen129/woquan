<?php
/**
 * 上传魔数校验单元测试（176号令第七条第（六）项）。
 * 不依赖数据库：只构造带不同文件头的临时文件，验证 MagicBytesGuard::verify 的判定。
 */
declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Core\MagicBytesGuard;
use PHPUnit\Framework\TestCase;

final class MagicBytesGuardTest extends TestCase
{
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            if (is_file($f)) @unlink($f);
        }
        parent::tearDown();
    }

    private function writeBytes(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'magic_');
        file_put_contents($path, $bytes);
        $this->tmpFiles[] = $path;
        return $path;
    }

    public function testPngHeaderAccepted(): void
    {
        $p = $this->writeBytes("\x89PNG\r\n\x1a\n" . str_repeat("\0", 32));
        $this->assertTrue(MagicBytesGuard::verify($p, 'png'));
    }

    public function testJpegHeaderAccepted(): void
    {
        $p = $this->writeBytes("\xFF\xD8\xFF\xE0" . str_repeat("\0", 32));
        $this->assertTrue(MagicBytesGuard::verify($p, 'jpg'));
    }

    public function testZipFamilyAcceptedForDocx(): void
    {
        $p = $this->writeBytes("PK\x03\x04" . str_repeat("\0", 32));
        $this->assertTrue(MagicBytesGuard::verify($p, 'docx'));
        $this->assertTrue(MagicBytesGuard::verify($p, 'xlsx'));
        $this->assertTrue(MagicBytesGuard::verify($p, 'zip'));
    }

    public function testPdfHeaderAccepted(): void
    {
        $p = $this->writeBytes("%PDF-1.7\n" . str_repeat('a', 32));
        $this->assertTrue(MagicBytesGuard::verify($p, 'pdf'));
    }

    public function testPhpPayloadDisguisedAsPngRejected(): void
    {
        // 文件名伪装成 .png，内容是 PHP webshell → 必须拒绝
        $p = $this->writeBytes("<?php system(\$_GET['c']); ?>");
        $this->assertFalse(MagicBytesGuard::verify($p, 'png'));
    }

    public function testPhpPayloadDisguisedAsTxtRejected(): void
    {
        $p = $this->writeBytes("hello\n<?php eval(\$_POST['x']); ?>");
        $this->assertFalse(MagicBytesGuard::verify($p, 'txt'));
    }

    public function testScriptTagInTextRejected(): void
    {
        $p = $this->writeBytes("<script>alert(1)</script>");
        $this->assertFalse(MagicBytesGuard::verify($p, 'txt'));
    }

    public function testPlainTextAccepted(): void
    {
        $p = $this->writeBytes("name,age\nAlice,30\nBob,25\n");
        $this->assertTrue(MagicBytesGuard::verify($p, 'csv'));
        $this->assertTrue(MagicBytesGuard::verify($p, 'txt'));
    }

    public function testUnknownExtDoesNotBlock(): void
    {
        // rar/7z 等未定义签名：魔数守卫不阻断（扩展名白名单负责）
        $p = $this->writeBytes("Rar!\x1a\x07\x00" . str_repeat("\0", 16));
        $this->assertTrue(MagicBytesGuard::verify($p, 'rar'));
    }

    public function testMismatchedSignatureRejected(): void
    {
        // GIF 内容冒充 PNG
        $p = $this->writeBytes("GIF89a" . str_repeat("\0", 32));
        $this->assertFalse(MagicBytesGuard::verify($p, 'png'));
    }

    public function testEmptyOrMissingFileRejected(): void
    {
        $p = $this->writeBytes('');
        $this->assertFalse(MagicBytesGuard::verify($p, 'png'));
        $this->assertFalse(MagicBytesGuard::verify('/no/such/file', 'png'));
    }

    public function testMp4HeaderAtOffset4Accepted(): void
    {
        $p = $this->writeBytes("\0\0\0\x18ftypmp42" . str_repeat("\0", 32));
        $this->assertTrue(MagicBytesGuard::verify($p, 'mp4'));
    }
}
