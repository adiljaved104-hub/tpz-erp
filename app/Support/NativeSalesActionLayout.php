<?php

namespace App\Support;

use Filament\Forms\Components\Repeater;
use Filament\Schemas\Schema;

/** Presentation only: retain original fields, paths, rules and action callbacks. */
final class NativeSalesActionLayout
{
    public static function configure(Schema $schema): Schema
    {
        $schema->columns(['default' => 1, 'md' => 2]);
        foreach ($schema->getComponents(withHidden: true) as $field) {
            $name = method_exists($field, 'getName') ? $field->getName() : '';
            $field->columnSpan(in_array($name, ['items', 'reason', 'correction_notice'], true) ? 'full' : 1);
            if ($field instanceof Repeater) {
                $field->columnSpanFull()->columns(['default' => 1, 'md' => 3]);
                foreach ($field->getChildComponents() as $child) {
                    if (method_exists($child, 'getName')) {
                        $child->columnSpan(['default' => 1, 'md' => in_array($child->getName(), ['product', 'product_id'], true) ? 2 : 1]);
                    } else {
                        $child->columnSpanFull();
                    }
                }
            }
        }

        return $schema;
    }
}
