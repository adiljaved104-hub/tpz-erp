<?php

namespace App\Support;

use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** Rearranges the existing fields without changing state paths, validation or pricing. */
final class NativeQuotationFormLayout
{
    public static function configure(Schema $schema): Schema
    {
        $details = $customer = $notes = $remaining = $totals = [];
        foreach ($schema->getComponents(withHidden: true) as $component) {
            if ($component instanceof Section && $component->getHeading() === 'Quotation Details') {
                foreach ($component->getChildSchema()->getComponents(withHidden: true) as $field) {
                    $name = method_exists($field, 'getName') ? $field->getName() : '';
                    if ($name === 'notes') {
                        $notes[] = $field;
                    } elseif (str_starts_with($name, 'customer_') && $name !== 'customer_history') {
                        $customer[] = $field;
                    } else {
                        $details[] = $field;
                    }
                }
            } elseif ($component instanceof Section && $component->getHeading() === 'Totals') {
                $totals[] = $component->heading('Quotation Summary')->columnSpan(1)->extraAttributes(['class' => 'tpz-record-summary']);
            } else {
                $remaining[] = $component->columnSpanFull();
            }
        }

        return $schema->columns(['default' => 1, 'lg' => 2])->components([
            Section::make('Quotation Details')->icon('heroicon-o-document-text')->schema($details)->columns(2),
            Section::make('Customer Information')->icon('heroicon-o-user')->schema($customer)->columns(2),
            ...$remaining,
            Section::make('Notes / Terms')->icon('heroicon-o-document-text')->schema($notes)
                ->description('Existing document terms and per-line discount / VAT rules remain unchanged.'),
            ...$totals,
        ]);
    }
}
