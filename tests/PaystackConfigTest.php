<?php

use PHPUnit\Framework\TestCase;

class PaystackConfigTest extends TestCase
{
    public function testFieldPrefixes()
    {
        $this->assertTrue(PaystackConfig::fieldPrefixValid('PAYSTACK_TEST_PUBLICKEY', 'pk_test_abc'));
        $this->assertTrue(PaystackConfig::fieldPrefixValid('PAYSTACK_TEST_SECRETKEY', ' sk_test_abc '));
        $this->assertTrue(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_PUBLICKEY', 'pk_live_abc'));
        $this->assertTrue(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_SECRETKEY', 'sk_live_abc'));
    }

    public function testWrongPrefixIsRejected()
    {
        $this->assertFalse(PaystackConfig::fieldPrefixValid('PAYSTACK_TEST_PUBLICKEY', 'pk_live_abc'));
        $this->assertFalse(PaystackConfig::fieldPrefixValid('PAYSTACK_TEST_SECRETKEY', 'pk_test_abc'));
        $this->assertFalse(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_PUBLICKEY', 'sk_live_abc'));
        $this->assertFalse(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_SECRETKEY', 'sk_test_abc'));
        $this->assertFalse(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_SECRETKEY', 'xsk_live_abc'));
        $this->assertFalse(PaystackConfig::fieldPrefixValid('PAYSTACK_MODE', 'pk_test_abc'));
    }

    public function testEmptyValueIsAllowed()
    {
        $this->assertTrue(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_SECRETKEY', ''));
        $this->assertTrue(PaystackConfig::fieldPrefixValid('PAYSTACK_LIVE_SECRETKEY', '  '));
    }

    public function testPrefixFor()
    {
        $this->assertSame('sk_live_', PaystackConfig::prefixFor('PAYSTACK_LIVE_SECRETKEY'));
        $this->assertNull(PaystackConfig::prefixFor('PAYSTACK_MODE'));
    }

    public function testKeyProblem()
    {
        $this->assertNull(PaystackConfig::keyProblem(true, 'pk_test_a', 'sk_test_a'));
        $this->assertNull(PaystackConfig::keyProblem(false, 'pk_live_a', 'sk_live_a'));
        $this->assertSame('key_mismatch', PaystackConfig::keyProblem(false, 'pk_test_a', 'sk_test_a'));
        $this->assertSame('key_mismatch', PaystackConfig::keyProblem(true, 'pk_live_a', 'sk_live_a'));
        $this->assertSame('key_mismatch', PaystackConfig::keyProblem(true, 'pk_test_a', 'sk_live_a'));
        $this->assertSame('key_mismatch', PaystackConfig::keyProblem(true, 'sk_test_a', 'pk_test_a'));
        $this->assertSame('keys_missing', PaystackConfig::keyProblem(true, '', 'sk_test_a'));
        $this->assertSame('keys_missing', PaystackConfig::keyProblem(false, 'pk_live_a', ''));
    }

    public function testHaltValueCarriesTheUntilTimeAndAKeyHash()
    {
        $value = PaystackConfig::haltValue(1700000600, 'sk_live_abc');

        $this->assertSame(1, preg_match('/^1700000600\|[0-9a-f]{12}$/D', $value));
        $this->assertSame($value, PaystackConfig::haltValue(1700000600, 'sk_live_abc'));
        $this->assertStringNotContainsString('sk_live_abc', $value);
        $this->assertNotSame($value, PaystackConfig::haltValue(1700000600, 'sk_live_abd'));
    }

    public function testHaltOnlyAppliesToTheKeyThatWasRejected()
    {
        $stored = PaystackConfig::haltValue(101, 'sk_live_abc');

        $this->assertTrue(PaystackConfig::isHalted($stored, 'sk_live_abc', 100));
        $this->assertFalse(PaystackConfig::isHalted($stored, 'sk_live_other', 100), 'another key must not be hidden');
        $this->assertFalse(PaystackConfig::isHalted($stored, '', 100));
    }

    public function testHaltExpires()
    {
        $stored = PaystackConfig::haltValue(100, 'sk_live_abc');

        $this->assertFalse(PaystackConfig::isHalted($stored, 'sk_live_abc', 100));
        $this->assertFalse(PaystackConfig::isHalted($stored, 'sk_live_abc', 101));
        $this->assertTrue(PaystackConfig::isHalted(PaystackConfig::haltValue(101, 'sk_live_abc'), 'sk_live_abc', 100));
    }

    public function testAStoredValueThatIsNotUntilAndHashIsNotAHalt()
    {
        foreach (array('', '0', '999999999999', '999999999999|', '|' . substr(hash('sha256', 'sk_live_abc'), 0, 12), 'x|y') as $stored) {
            $this->assertFalse(PaystackConfig::isHalted($stored, 'sk_live_abc', 100), $stored);
        }
    }

    public function testSavingClearsTheHaltOnlyWhenTheModeOrItsSecretKeyChanged()
    {
        $this->assertFalse(PaystackConfig::haltClearedBySave(false, 'sk_live_a', false, 'sk_live_a'));
        $this->assertTrue(PaystackConfig::haltClearedBySave(false, 'sk_live_a', false, 'sk_live_b'));
        $this->assertTrue(PaystackConfig::haltClearedBySave(false, 'sk_live_a', true, 'sk_live_a'));
        $this->assertTrue(PaystackConfig::haltClearedBySave(true, 'sk_test_a', false, 'sk_live_a'));
        $this->assertFalse(PaystackConfig::haltClearedBySave(true, '', true, ''));
    }

    public function testPaidStateUsableNeedsALoadedLogableState()
    {
        $this->assertTrue(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 1)));
        $this->assertTrue(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => '1')));
        $this->assertFalse(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 0)));
        $this->assertFalse(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => '')));
        $this->assertFalse(PaystackConfig::paidStateUsable((object) array('id' => null, 'logable' => 1)));
        $this->assertFalse(PaystackConfig::paidStateUsable((object) array('id' => 0, 'logable' => 1)));
        $this->assertFalse(PaystackConfig::paidStateUsable(null));
        $this->assertFalse(PaystackConfig::paidStateUsable(false));
    }

    public function testPaidStateUsableRejectsASoftDeletedState()
    {
        $this->assertFalse(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 1, 'deleted' => 1)));
        $this->assertFalse(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 1, 'deleted' => '1')));
        $this->assertTrue(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 1, 'deleted' => 0)));
        $this->assertTrue(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 1, 'deleted' => '0')));
        $this->assertTrue(PaystackConfig::paidStateUsable((object) array('id' => 5, 'logable' => 1, 'deleted' => false)));
    }

    public function testLogRowsAreDroppedOnlyAboveTheSeverityTheModuleWrites()
    {
        $this->assertFalse(PaystackConfig::logRowsDropped(0));
        $this->assertFalse(PaystackConfig::logRowsDropped(1));
        $this->assertFalse(PaystackConfig::logRowsDropped(3));
        $this->assertTrue(PaystackConfig::logRowsDropped(4));
        $this->assertTrue(PaystackConfig::logRowsDropped(5));
    }

    public function testAHaltWithAMinuteLeftIsStillActiveForTheWriteSkipButOneAboutToEndIsNot()
    {
        $now = 1700000000;

        $this->assertTrue(PaystackConfig::isHalted(PaystackConfig::haltValue($now + 600, 'sk_live_abc'), 'sk_live_abc', $now + 60));
        $this->assertFalse(PaystackConfig::isHalted(PaystackConfig::haltValue($now + 60, 'sk_live_abc'), 'sk_live_abc', $now + 60));
        $this->assertFalse(PaystackConfig::isHalted(PaystackConfig::haltValue($now + 600, 'sk_live_abc'), 'sk_live_other', $now + 60), 'a halt of another key is rewritten');
    }

    protected function setUp(): void
    {
        Configuration::$values = array();
    }

    private function seed(array $values)
    {
        Configuration::$values = $values;
    }

    public function testModeIsTestOnlyWhenTheStoredValueIsOne()
    {
        $this->assertFalse(PaystackConfig::isTestMode(), 'unset is live');

        foreach (array('1' => true, 1 => true, '0' => false, 0 => false, '' => false, '2' => false) as $stored => $expected) {
            $this->seed(array('PAYSTACK_MODE' => $stored));
            $this->assertSame($expected, PaystackConfig::isTestMode(), var_export($stored, true));
        }
    }

    public function testKeysComeFromTheSelectedModeWithAllWhitespaceRemoved()
    {
        $this->seed(array(
            'PAYSTACK_MODE' => '1',
            'PAYSTACK_TEST_PUBLICKEY' => " pk_test_a b\n",
            'PAYSTACK_TEST_SECRETKEY' => "\tsk_test_c ",
            'PAYSTACK_LIVE_PUBLICKEY' => 'pk_live_x',
            'PAYSTACK_LIVE_SECRETKEY' => 'sk_live_y',
        ));
        $this->assertSame('pk_test_ab', PaystackConfig::publicKey());
        $this->assertSame('sk_test_c', PaystackConfig::secretKey());

        Configuration::$values['PAYSTACK_MODE'] = '0';
        $this->assertSame('pk_live_x', PaystackConfig::publicKey());
        $this->assertSame('sk_live_y', PaystackConfig::secretKey());
    }

    public function testAnUnsetKeyIsAnEmptyString()
    {
        $this->assertSame('', PaystackConfig::publicKey());
        $this->assertSame('', PaystackConfig::secretKey());
    }

    private function liveKeys(array $extra = array())
    {
        return $extra + array(
            'PAYSTACK_MODE' => '0',
            'PAYSTACK_LIVE_PUBLICKEY' => 'pk_live_a',
            'PAYSTACK_LIVE_SECRETKEY' => 'sk_live_b',
        );
    }

    public function testUnavailableReasonIsNullForKeysThatFitTheModeAndNoHalt()
    {
        $this->seed($this->liveKeys());
        $this->assertNull(PaystackConfig::unavailableReason());

        $this->seed($this->liveKeys(array('PAYSTACK_HALT_UNTIL' => '')));
        $this->assertNull(PaystackConfig::unavailableReason());
    }

    public function testUnavailableReasonReportsMissingKeys()
    {
        $this->assertSame('keys_missing', PaystackConfig::unavailableReason());

        $this->seed($this->liveKeys(array('PAYSTACK_LIVE_SECRETKEY' => '  ')));
        $this->assertSame('keys_missing', PaystackConfig::unavailableReason());
    }

    public function testUnavailableReasonReportsKeysOfTheOtherMode()
    {
        $this->seed($this->liveKeys(array('PAYSTACK_MODE' => '1')) + array(
            'PAYSTACK_TEST_PUBLICKEY' => 'pk_live_a',
            'PAYSTACK_TEST_SECRETKEY' => 'sk_live_b',
        ));
        $this->assertSame('key_mismatch', PaystackConfig::unavailableReason());
    }

    public function testUnavailableReasonIsHaltedOnlyForTheRejectedSecretKeyAndUntilItExpires()
    {
        $this->seed($this->liveKeys(array('PAYSTACK_HALT_UNTIL' => PaystackConfig::haltValue(time() + 600, 'sk_live_b'))));
        $this->assertSame('halted', PaystackConfig::unavailableReason());

        $this->seed($this->liveKeys(array('PAYSTACK_HALT_UNTIL' => PaystackConfig::haltValue(time() + 600, 'sk_live_other'))));
        $this->assertNull(PaystackConfig::unavailableReason(), 'a halt of another key does not apply');

        $this->seed($this->liveKeys(array('PAYSTACK_HALT_UNTIL' => PaystackConfig::haltValue(time() - 1, 'sk_live_b'))));
        $this->assertNull(PaystackConfig::unavailableReason(), 'an expired halt does not apply');
    }

    public function testAKeyProblemBeatsAHalt()
    {
        $this->seed(array('PAYSTACK_HALT_UNTIL' => PaystackConfig::haltValue(time() + 600, '')));
        $this->assertSame('keys_missing', PaystackConfig::unavailableReason());
    }
}
