<?php

namespace Tests\Unit\Helpers;

use App\Helpers\UserMessage;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UserMessageTest extends TestCase
{
    public function test_a_thai_message_is_kept(): void
    {
        $this->assertSame('ไม่พบข้อมูล', UserMessage::from(new RuntimeException(' ไม่พบข้อมูล '), 'fallback'));
    }

    public function test_a_technical_or_empty_message_is_replaced(): void
    {
        $this->assertSame('fallback', UserMessage::from(new RuntimeException('Undefined array key 1'), 'fallback'));
        $this->assertSame('fallback', UserMessage::from(new RuntimeException, 'fallback'));
    }

    public function test_a_database_error_is_replaced_even_with_thai_values(): void
    {
        $this->assertSame('fallback', UserMessage::from(new PDOException("Duplicate entry 'สมชาย'"), 'fallback'));
    }
}
