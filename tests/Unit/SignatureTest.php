<?php

namespace CashierGaranti\Tests\Unit;

use CashierGaranti\Garanti\Signature;
use PHPUnit\Framework\TestCase;

/**
 * The worked examples from the Kart Saklama / Switch docs.
 */
class SignatureTest extends TestCase
{
    protected function signature(): Signature
    {
        return new Signature('CC82C381E078482AB328943FCCB7100C', '123asdASD@');
    }

    public function test_request_header(): void
    {
        $header = $this->signature()->requestHeader('unique_request_id', 'your_user_id', '15032021151020');

        $this->assertSame('1188B66CDFDDBAAD848CDFCC0749E1B41BC0AD8BD7F9D6004E45517400095933', $header['hashedData']);
        $this->assertSame('CC82C381E078482AB328943FCCB7100C', $header['swtId']);
    }

    public function test_response_header_with_an_epoch_or_iso_timestamp(): void
    {
        $header = [
            'requestId' => 'ba0e96080c7b4216847ef71197d4ad06',
            'swtId' => 'CC82C381E078482AB328943FCCB7100C',
            'returnCode' => '00',
            'reasonCode' => '00',
            'message' => 'Başarılı',
            'timestamp' => 1615734734018,
            'hashedData' => '937D994CF3CB41912FE90595FD431197DB809B9C968B4C9F652B637434BCAAA5',
        ];

        $this->assertTrue($this->signature()->verifyResponseHeader($header));

        // The same instant as an ISO-8601 string, as the test environment actually sends it.
        $this->assertTrue($this->signature()->verifyResponseHeader(['timestamp' => '2021-03-14T15:12:14.018+00:00'] + $header));
        $this->assertTrue($this->signature()->verifyResponseHeader(['timestamp' => '2021-03-14T15:12:14.018+0000'] + $header));

        $this->assertFalse($this->signature()->verifyResponseHeader(['returnCode' => '01'] + $header));
        $this->assertFalse($this->signature()->verifyResponseHeader(['hashedData' => ''] + $header));
    }

    public function test_3d_request_and_callback(): void
    {
        $this->assertSame('896F569528570C0735D319F9EA16B465B89EDC2E91362A28DD6D130FFCA728C8', $this->signature()->threeDsRequest([
            'swtId' => 'CC82C381E078482AB328943FCCB7100C',
            'orderId' => 'unique_order_id',
            'txnType' => 'sales',
            'txnAmount' => '1.45',
            'txnInstallmentCount' => '0',
            'successUrl' => 'https://eticaret.garanti.com.tr/destek/postback.aspx',
            'failureUrl' => 'https://eticaret.garanti.com.tr/destek/postback.aspx',
            'txnTimestamp' => '18032021222930',
            'txnCurrencyCode' => '949',
        ]));

        $callback = [
            'requestId' => '01032021191812',
            'swtId' => 'CC82C381E078482AB328943FCCB7100C',
            'returnCode' => '00',
            'reasonCode' => '00',
            'message' => 'Başarılı',
            'hashedData' => '5A9AAE6D755B8662042C02A2645108F4998EAFA2E8DF52121A259ADBF26877E0',
        ];

        $this->assertTrue($this->signature()->verifyThreeDsCallback($callback));
        $this->assertFalse($this->signature()->verifyThreeDsCallback(['returnCode' => '01'] + $callback));
    }

    public function test_card_entry_page_callback(): void
    {
        $fields = [
            'token' => '99024FBE3B194F7F850D9D59DADDC657',
            'requestId' => 'ea284207981d4f7c90851dc0d801f17c',
            'success' => 'true',
            'hashedData' => 'D7F2BA7B72DEAD12BD4A832154B7676B350D1E137FBD7099C53A69E815A6A8E0',
        ];

        $this->assertTrue($this->signature()->verifyCardPageCallback($fields));
        $this->assertFalse($this->signature()->verifyCardPageCallback(['token' => 'OTHER'] + $fields));
    }
}
