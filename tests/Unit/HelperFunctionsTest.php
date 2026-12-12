<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Helpers/functions.php';

class HelperFunctionsTest extends TestCase
{
    public function testSanitizeFilenameRemovesPathTraversal()
    {
        $input = '../../etc/passwd';
        $sanitized = sanitizeFilename($input);
        $this->assertFalse(strpos($sanitized, '..') !== false);
        $this->assertFalse(strpos($sanitized, '/') !== false);
        $this->assertFalse(strpos($sanitized, '\\') !== false);

        // Multi-dot nested traversal sequence (....)
        $nested = sanitizeFilename('....//....//secret.txt');
        $this->assertFalse(strpos($nested, '..') !== false);
        $this->assertEquals('secret.txt', $nested);
    }

    public function testSanitizeFilenameRemovesIllegalCharacters()
    {
        $input = 'my*file?name:<test>.png';
        $sanitized = sanitizeFilename($input);
        $this->assertFalse(strpos($sanitized, '*') !== false);
        $this->assertFalse(strpos($sanitized, '?') !== false);
        $this->assertFalse(strpos($sanitized, '<') !== false);
        $this->assertFalse(strpos($sanitized, '>') !== false);
    }

    public function testSafeRedirectPathPreventsOpenRedirects()
    {
        $this->assertEquals('/projects/5/files', safeRedirectPath('/projects/5/files'));
        $this->assertEquals('/projects', safeRedirectPath('//evil.com/phish'));
        $this->assertEquals('/projects', safeRedirectPath('https://evil.com'));
        $this->assertEquals('/projects', safeRedirectPath("/\\evil.com"));
        $this->assertEquals('/projects', safeRedirectPath(''));
        $this->assertEquals('/projects', safeRedirectPath(null));
    }

    public function testGetClientIpIgnoresUntrustedForwardedFor()
    {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
        $GLOBALS['app_config']['rate_limit']['trusted_proxies'] = [];

        $this->assertEquals('198.51.100.10', getClientIp());
    }

    public function testFormatFileSize()
    {
        $this->assertEquals('0 B', formatFileSize(0));
        $this->assertEquals('1 KB', formatFileSize(1024));
        $this->assertEquals('1 MB', formatFileSize(1048576));
        $this->assertEquals('1.5 MB', formatFileSize(1572864));
    }

    public function testIsTextPreviewable()
    {
        $this->assertTrue(isTextPreviewable('php'));
        $this->assertTrue(isTextPreviewable('js'));
        $this->assertTrue(isTextPreviewable('md'));
        $this->assertTrue(isTextPreviewable('json'));
        $this->assertFalse(isTextPreviewable('exe'));
        $this->assertFalse(isTextPreviewable('zip'));
    }

    public function testIsImagePreviewable()
    {
        $this->assertTrue(isImagePreviewable('png'));
        $this->assertTrue(isImagePreviewable('jpg'));
        $this->assertTrue(isImagePreviewable('svg'));
        $this->assertFalse(isImagePreviewable('pdf'));
    }

    public function testHtmlEscapeFunction()
    {
        $raw = '<script>alert("xss")</script>';
        $escaped = e($raw);
        $this->assertEquals('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $escaped);
    }
}
