<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_june_split_has_no_cent_drift(): void
    {
        [$partner, $km] = Money::split(Money::cents('29245.95'), '70.00');

        $this->assertSame('20472.17', Money::format($partner));
        $this->assertSame('8773.78', Money::format($km));
    }

    public function test_unit_a_and_b_splits_match_the_pdfs(): void
    {
        [$a, $aKm] = Money::split(Money::cents('39664.73'), '70.00');
        $this->assertSame(['27765.31', '11899.42'], [Money::format($a), Money::format($aKm)]);

        [$b, $bKm] = Money::split(Money::cents('12978.93'), '70.00');
        $this->assertSame(['9085.25', '3893.68'], [Money::format($b), Money::format($bKm)]);
    }

    public function test_unit_b_dues_use_the_stored_rate(): void
    {
        $this->assertSame('4154.03', Money::format(Money::mulQty(Money::cents('180.61'), '23')));
    }

    public function test_negative_net_splits_symmetrically(): void
    {
        $this->assertSame([-700, -300], Money::split(-1000, '70.00'));
    }

    public function test_cents_parses_exact_strings(): void
    {
        $this->assertSame(4586387, Money::cents('45863.87'));
        $this->assertSame(10, Money::cents('0.1'));
        $this->assertSame(-100000, Money::cents('-1000'));
    }
}