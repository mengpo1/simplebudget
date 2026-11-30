<?php

namespace Tests\Unit\Finance;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * INV-01: no binary floating point in the application code. The check reads the PHP tokens of every
 * file under app/, database/ and routes/: a float literal, cast, type or function, a division (which
 * yields a float in PHP: use intdiv), a float or decimal Eloquent cast and a float or decimal column
 * are caught wherever they are written.
 */
class NoFloatInApplicationCodeTest extends TestCase
{
    private const FORBIDDEN_NAMES = [
        'float', 'double', 'real', 'decimal', 'unsigneddecimal', 'floatval', 'doubleval',
        'round', 'floor', 'ceil', 'fdiv', 'fmod', 'number_format',
    ];

    private const SCANNED_DIRECTORIES = ['app', 'database', 'routes'];

    public function test_application_code_never_uses_floating_point(): void
    {
        $violations = [];

        foreach (self::SCANNED_DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/'.$directory));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    foreach ($this->floatsIn((string) file_get_contents($file->getPathname())) as $found) {
                        $violations[] = "{$file->getPathname()}: {$found}";
                    }
                }
            }
        }

        $this->assertSame([], $violations, 'Floating point found in application code.');
    }

    public function test_the_check_itself_recognises_every_form_of_float(): void
    {
        $samples = [
            'literal' => '$a = 0.1;',
            'cast' => '$a = (float) $b;',
            'function' => '$a = round($b);',
            'type' => 'function f(float $a) {}',
            'division' => '$euros = $cents / 100;',
            'division assignment' => '$cents /= 100;',
            'eloquent cast' => "\$casts = ['amount' => 'decimal:2'];",
            'eloquent float cast' => "\$casts = ['amount' => 'float'];",
            'column' => "\$table->decimal('amount', 12, 2);",
        ];

        foreach ($samples as $form => $code) {
            $this->assertNotSame([], $this->floatsIn('<?php '.$code), "Not recognised: {$form}");
        }
        $this->assertSame([], $this->floatsIn("<?php \$cents = intdiv(\$a, 100) + \$b % 100; \$path = 'a/b'; // 1/2"));
    }

    /**
     * @return list<string>
     */
    private function floatsIn(string $code): array
    {
        $found = [];
        foreach (token_get_all($code) as $token) {
            if ($token === '/') {
                $found[] = 'division operator';

                continue;
            }
            if (! is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            $literal = strtolower(trim($text, '\'"'));
            $isFloat = $id === T_DNUMBER || $id === T_DOUBLE_CAST || $id === T_DIV_EQUAL
                || ($id === T_STRING && in_array(strtolower($text), self::FORBIDDEN_NAMES, true))
                || ($id === T_CONSTANT_ENCAPSED_STRING && preg_match('/^(float|double|real|decimal(:\d+)?)$/', $literal) === 1);
            if ($isFloat) {
                $found[] = "line {$line}: {$text}";
            }
        }

        return $found;
    }
}
