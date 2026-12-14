<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class NativeSalesVisualLayoutTest extends TestCase
{
    public function test_native_cards_stretch_without_decorating_the_flex_wrapper(): void
    {
        $css = file_get_contents(__DIR__.'/../../resources/css/filament/admin/h31-native-sales-panels.css');
        $css = preg_replace('~/\*.*?\*/~s', '', $css);
        $selector = '.tpz-operational-form-dialog:has(.tpz-native-sales-heading) .fi-section';
        preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $card);

        $this->assertArrayHasKey(1, $card);
        $this->assertStringContainsString('align-self:stretch;', $card[1]);
        $this->assertStringContainsString('width:100%;', $card[1]);
        $this->assertStringContainsString('min-width:0;', $card[1]);

        // Filament's .fi-sc-section wraps .fi-section in a flex column. A
        // second border/start-aligned card here caused every affected drawer
        // to show a full-width empty shell around a shrink-wrapped inner card.
        preg_match_all('/([^{}]+)\{([^{}]+)\}/', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as $rule) {
            if (preg_match('/\.fi-sc-section(?:[\s,:]|$)/', trim($rule[1]))) {
                $this->assertDoesNotMatchRegularExpression('/(?:^|;)\s*(?:border|box-shadow)\s*:/', $rule[2]);
            }
        }
    }

    public function test_green_sales_sidebar_uses_the_persistent_sales_root_only(): void
    {
        $css = file_get_contents(__DIR__.'/../../resources/css/filament/admin/h31-sales-overview.css');
        preg_match('/([^{}]+)\{[^{}]*background:#00c878[^{}]*\}/', $css, $active);

        $this->assertArrayHasKey(1, $active);
        $this->assertStringContainsString(':has(.tpz-reference-sales)', $active[1]);
        $this->assertStringNotContainsString(':has(.tpz-sales-overview-final)', $active[1]);
        $this->assertStringContainsString('.fi-sidebar-item.fi-active', $active[1]);
        $this->assertStringContainsString('[href*="sales-workspace"]', $active[1]);
        $this->assertStringContainsString('body:not(.tpz-accounting-body)', $active[1]);
    }
}
