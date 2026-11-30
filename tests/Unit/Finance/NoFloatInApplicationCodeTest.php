<?php

namespace Tests\Unit\Finance;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * INV-01: no binary floating point in the application code. The check reads the PHP tokens of every
 * file under app/, so a float literal, a float cast, a float type or a float-returning function is
 * caught wherever it is written.
 */
class NoFloatInApplicationCodeTest extends TestCase
{
    private const FORBIDDEN_NAMES = ['float', 'double', 'floatval', 'doubleval', 'round', 'floor', 'ceil', 'fdiv', 'fmod', 'number_format'];

    public function test_application_code_never_uses_floating_point(): void
    {
        $violations = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app'));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (! is_array($token)) {
                    continue;
                }
                [$id, $text, $line] = $token;
                $isFloat = $id === T_DNUMBER || $id === T_DOUBLE_CAST
                    || ($id === T_STRING && in_array(strtolower($text), self::FORBIDDEN_NAMES, true));
                if ($isFloat) {
                    $violations[] = "{$file->getPathname()}:{$line}: {$text}";
                }
            }
        }

        $this->assertSame([], $violations, 'Floating point found in application code.');
    }

    public function test_the_check_itself_recognises_floats(): void
    {
        $tokens = array_filter(token_get_all('<?php $a = 0.1; $b = (float) $c; $d = round($e);'), 'is_array');
        $ids = array_column($tokens, 0);

        $this->assertContains(T_DNUMBER, $ids);
        $this->assertContains(T_DOUBLE_CAST, $ids);
        $this->assertContains('round', array_column($tokens, 1));
    }
}
