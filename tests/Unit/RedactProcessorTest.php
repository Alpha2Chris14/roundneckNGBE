<?php

namespace Tests\Unit;

use App\Logging\RedactProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class RedactProcessorTest extends TestCase
{
    public function test_secrets_and_personal_data_are_removed_from_log_records(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Charge for jane.doe@example.com card 4242 4242 4242 4242 failed',
            ['password' => 'hunter2', 'nested' => ['api_key' => 'sk_live_x', 'note' => 'Authorization: Bearer abc.def.ghi'], 'order' => 'SO-1']);
        $out = (new RedactProcessor())($record);

        $this->assertStringNotContainsString('jane.doe', $out->message);
        $this->assertStringContainsString('j***@example.com', $out->message);
        $this->assertStringNotContainsString('4242', $out->message);
        $this->assertSame('[redacted]', $out->context['password']);
        $this->assertSame('[redacted]', $out->context['nested']['api_key']);
        $this->assertStringNotContainsString('abc.def.ghi', $out->context['nested']['note']);
        $this->assertSame('SO-1', $out->context['order']);
    }
}
