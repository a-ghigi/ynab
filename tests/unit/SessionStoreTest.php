<?php

namespace Tests\Unit;

use App\Libraries\EnableBanking\SessionStore;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SessionStoreTest extends CIUnitTestCase
{
    public function testIdentificationHashIsKeptWhole(): void
    {
        // same first part (the fields hashed), different digest: a Fineco card and a PayPal account
        $head = str_repeat('W', 200);
        $card = SessionStore::row(['uid' => 'u1', 'identification_hash' => $head . '.GaBdMLUrzM2WvC+Vi0r40z9ftYXswNRd/jD/3+3f/6o=', 'cash_account_type' => 'CARD'], 3);
        $pp   = SessionStore::row(['uid' => 'u2', 'identification_hash' => $head . '.E3/5oXrpUjKw9heKvwUZG1C5W+l2BW4oYWtnkzjQpOE='], 5);

        $this->assertSame(245, strlen($card['identification_hash']));
        $this->assertNotSame($card['identification_hash'], $pp['identification_hash']);
        $this->assertSame(3, $card['bank_session_id']);
        $this->assertSame('CARD', $card['cash_account_type']);
        $this->assertNull($pp['iban']);
    }
}
