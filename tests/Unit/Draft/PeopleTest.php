<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use LogicException;
use Modules\ActivityReport\Domain\Draft\DistinctPeople;
use Modules\ActivityReport\Domain\Draft\MembershipBook;
use Modules\ActivityReport\Domain\Draft\People;
use PHPUnit\Framework\TestCase;

final class PeopleTest extends TestCase
{
    public function test_an_account_counts_once_whatever_its_capitals(): void
    {
        $this->assertSame(4, new People(['A', 'a', 'b'], guests: 1, unidentified: 1)->count());
    }

    public function test_it_can_be_neither_queued_nor_cached_nor_sent(): void
    {
        foreach ([serialize(...), json_encode(...)] as $store) {
            try {
                $store(new People(['secret-account']));
                $this->fail('It was stored');
            } catch (LogicException $refused) {
                $this->assertStringNotContainsString('secret-account', $refused->getMessage());
            }
        }
    }

    public function test_dumping_whatever_holds_accounts_hides_them(): void
    {
        $people = new People(['secret-account']);
        $distinct = new DistinctPeople;
        $distinct->add($people);
        $book = new MembershipBook;
        $book->write('2026-01-01', ['secret-account' => AssociationMembershipStatus::Member]);

        ob_start();
        var_dump($people, $distinct, $book);

        $this->assertStringNotContainsString('secret-account', (string) ob_get_clean());
    }
}
