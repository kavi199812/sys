<?php

namespace Tests\Unit;

use App\Utils\SerialNumberUtil;
use Tests\TestCase;

class SerialNumberUtilTest extends TestCase
{
    public function test_parse_serial_input_handles_mixed_delimiters()
    {
        $util = new SerialNumberUtil();

        $raw = " SN-001 \n SN-002,SN-003; SN-004\r\n\r\n ";
        $parsed = $util->parseSerialInput($raw);

        $this->assertSame(['SN-001', 'SN-002', 'SN-003', 'SN-004'], $parsed);
    }

    public function test_validate_serial_list_accepts_exact_unique_count()
    {
        $util = new SerialNumberUtil();

        $validated = $util->validateSerialList(['A-100', 'A-101', 'A-102'], 3, 'UPS 650VA');

        $this->assertCount(3, $validated);
    }

    public function test_validate_serial_list_rejects_count_mismatch()
    {
        $util = new SerialNumberUtil();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected 3 serial number(s), but received 2');

        $util->validateSerialList(['A-100', 'A-101'], 3, 'UPS 650VA');
    }

    public function test_validate_serial_list_rejects_case_insensitive_duplicates()
    {
        $util = new SerialNumberUtil();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate serial number(s) entered');

        $util->validateSerialList(['sn-100', 'SN-100'], 2, 'Router');
    }

    public function test_validate_serial_list_rejects_fractional_quantity()
    {
        $util = new SerialNumberUtil();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('positive whole-number quantity');

        $util->validateSerialList(['SN-1'], 1.5, 'Cable Box');
    }
}
