<?php

namespace Eppitnic\Tests\Unit;

use Eppitnic\Support\Validate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validate::isDomain(): a .it name that can be punycode-encoded and has one
 * spelling, in Unicode or punycode, in any case. Which labels and characters
 * the registry assigns is left to it.
 */
final class ValidateDomainTest extends TestCase
{
    #[DataProvider('accepted')]
    public function testAccepts(string $name): void {
        $this->assertTrue(Validate::isDomain($name), $name);
    }

    public static function accepted(): array {
        return [
            'plain'                       => ['example.it'],
            'digits and hyphens'          => ['my-site-2.it'],
            'hyphens in positions 3-4'    => ['ab--cd.it'],
            'hyphens in positions 3-4, IDN' => ['àb--cd.it'],
            'one character'               => ['a.it'],
            'upper case'                  => ['EXAMPLE.IT'],
            'longest label'               => [str_repeat('a', 63) . '.it'],
            'sharp s'                     => ['sesamstraße.it'],
            'sharp s, upper case'         => ['SESAMSTRAßE.IT'],
            'accented'                    => ['città.it'],
            'accented, upper case'        => ['CITTÀ.IT'],
            'decomposed accent'           => ["citta\u{0300}.it"],
            'umlaut'                      => ['bäckerei-gasser.it'],
            'punycode'                    => ['xn--sesamstrae-e4a.it'],
            'upper-case punycode'         => ['XN--CITT-3NA.IT'],
            'below a province'            => ['respect.bz.it'],
            'province, upper case'        => ['name.BZ.it'],
            'below a name with umlaut'    => ['name.südtirol.it'],
            'below a punycode name'       => ['name.xn--sdtirol-n2a.it'],
            'three labels'                => ['sub.example.it'],
            'three labels, IDN'           => ['www.città.it'],
            'four labels'                 => ['a.b.example.it'],
            'Cyrillic'                    => ['пример.it'],
            'Han'                         => ['日本.it'],
            'punycode of a Cyrillic name' => ['xn--e1afmkfd.it'],
        ];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $name): void {
        $this->assertFalse(Validate::isDomain($name), $name);
    }

    public static function refused(): array {
        return [
            'empty'                       => [''],
            'no label'                    => ['.it'],
            'another TLD'                 => ['example.com'],
            'another TLD, three labels'   => ['www.example.it.com'],
            'TLD only'                    => ['it'],
            'TLD is not last'             => ['example.it.de'],
            'no TLD'                      => ['example'],
            'empty label'                 => ['ex..it'],
            'leading hyphen'              => ['-example.it'],
            'trailing hyphen'             => ['example-.it'],
            'label of 64'                 => [str_repeat('a', 64) . '.it'],
            'underscore'                  => ['ex_ample.it'],
            'space'                       => ['ex ample.it'],
            'slash'                       => ['a/b.it'],
            'question mark, three labels' => ['a?b.bz.it'],
            'NUL'                         => ["a\0b.it"],
            'NUL, three labels'           => ["a.b\0c.it"],
            'tab'                         => ["a\tb.it"],
            'newline'                     => ["a\nb.it"],
            'percent'                     => ['a%2fb.it'],
            'hash'                        => ['a#b.it'],
            'XML special'                 => ['a<b&c.it'],
            'full-width Latin'            => ['ｓｅｓａｍ.it'],
            'full-width, three labels'   => ['ｓｅｓａｍ.bz.it'],
            'full-width, first of three' => ['ｓｕｂ.example.it'],
            'ligature'                    => ['ﬁsh.it'],
            'invalid punycode'            => ['xn--zz.it'],
            'invalid punycode, 3 labels' => ['xn--zz.bz.it'],
            'empty label, three labels'   => ['a..bz.it'],
            'leading hyphen, 3 labels'   => ['sub.-example.it'],
            'label of 64, three labels'   => ['www.' . str_repeat('a', 64) . '.it'],
            'invalid UTF-8'               => ["a\xc3.it"],
        ];
    }
}
