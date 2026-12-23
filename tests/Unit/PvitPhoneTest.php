<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payments\Pvit\PvitPhone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PVit wants digits only, and a Gabonese number in its local form (074…). */
class PvitPhoneTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function usableNumbers(): array
    {
        return [
            'local' => ['074010203', '074010203'],
            'local with separators' => ['074 01-02.03', '074010203'],
            'international, without the leading zero' => ['+241 74 01 02 03', '074010203'],
            'international, with the leading zero' => ['+241 074 01 02 03', '074010203'],
            'international, 00 prefix' => ['0024174010203', '074010203'],
            'eight digits' => ['01720102', '01720102'],
            'foreign' => ['+33 6 12 34 56 78', '33612345678'],
            'foreign, with the optional zero' => ['+33 (0)6 12 34 56 78', '33612345678'],
            'Gabonese, with the optional zero' => ['+241 (0)74 01 02 03', '074010203'],
        ];
    }

    #[DataProvider('usableNumbers')]
    public function test_it_formats_a_usable_number(string $typed, string $expected): void
    {
        $this->assertSame($expected, PvitPhone::format($typed));
    }

    /** @return array<string, array{string|null}> */
    public static function unusableNumbers(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'too short' => ['1234'],
            'no digit' => ['non communiqué'],
            'an extension' => ['074010203 poste 12'],
            'two numbers in one field' => ['074010203 / 066010203'],
        ];
    }

    #[DataProvider('unusableNumbers')]
    public function test_it_rejects_an_unusable_number(?string $typed): void
    {
        $this->assertNull(PvitPhone::format($typed));
    }
}
