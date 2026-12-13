<?php

namespace Tests\Unit;

use App\Support\WorkspaceCsvDownload;
use PHPUnit\Framework\TestCase;

class WorkspaceCsvDownloadTest extends TestCase
{
    public function test_export_text_cannot_be_interpreted_as_a_spreadsheet_formula(): void
    {
        foreach (['=HYPERLINK("https://example.invalid")', '+1+1', '-1+1', '@SUM(1)', "\t=1+1", '  =1+1'] as $value) {
            $this->assertSame("'".$value, WorkspaceCsvDownload::cell($value));
        }
        $this->assertSame('105.00', WorkspaceCsvDownload::cell('105.00'));
        $this->assertSame('Quotation customer', WorkspaceCsvDownload::cell('Quotation customer'));
        $this->assertSame('', WorkspaceCsvDownload::cell(null));
    }
}
