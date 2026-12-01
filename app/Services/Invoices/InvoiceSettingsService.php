<?php

namespace App\Services\Invoices;

use App\Enums\InvoicePermission;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\InvoiceAuthorization;
use App\Services\ReferenceSequenceService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceSettingsService
{
    public const TERMS_EN = "1 Year Manufacturer Warranty.\nGoods once sold will not be returned or exchanged unless defective.\nWarranty covers manufacturing defects only. Physical or liquid damage voids warranty.\nOriginal invoice must be presented for warranty claims.";

    public const TERMS_AR = "ضمان الشركة المصنعة لمدة سنة واحدة.\nالبضاعة المباعة لا تُرد ولا تُستبدل إلا إذا كانت معيبة.\nيغطي الضمان عيوب التصنيع فقط، ويلغى الضمان في حال الضرر المادي أو السوائل.\nيجب إبراز الفاتورة الأصلية للمطالبة بالضمان.";

    public function __construct(
        private readonly InvoiceAuthorization $authorization,
        private readonly ActivityLogger $activity,
        private readonly ReferenceSequenceService $references,
    ) {}

    public function settings(): InvoiceSetting
    {
        return InvoiceSetting::query()->find(1) ?? (new InvoiceSetting)->forceFill([
            'id' => 1, 'invoice_prefix' => 'TP-INV', 'starting_number' => 9153, 'vat_rate' => '5.00',
            'terms_en' => self::TERMS_EN, 'terms_ar' => self::TERMS_AR,
            'renewed_terms_en' => null, 'renewed_terms_ar' => null,
            'company_stamp_path' => null, 'show_stamp_by_default' => true,
            'quotation_terms_en' => self::TERMS_EN, 'quotation_terms_ar' => self::TERMS_AR,
            'proforma_terms_en' => self::TERMS_EN, 'proforma_terms_ar' => self::TERMS_AR,
        ]);
    }

    public function nextInvoiceNumber(?InvoiceSetting $settings = null): int
    {
        $settings ??= $this->settings();

        return $this->references->currentTaxInvoiceNextNumber((int) $settings->starting_number);
    }

    public function save(array $data, User $actor): InvoiceSetting
    {
        $this->authorization->authorize($actor, InvoicePermission::SettingsManage);

        validator($data, [
            'footer_branding' => ['prohibited'],
            'company_stamp_path' => ['prohibited'],
            'show_stamp_by_default' => ['prohibited'],
            'renewed_terms_en' => ['nullable', 'string', 'max:10000'],
            'renewed_terms_ar' => ['nullable', 'string', 'max:10000'],
        ])->validate();

        return DB::transaction(function () use ($data, $actor): InvoiceSetting {
            $settings = InvoiceSetting::query()->lockForUpdate()->find(1) ?? (new InvoiceSetting)->forceFill(['id' => 1]);
            $startingNumber = (int) ($settings->starting_number ?: 9153);
            $requested = (int) ($data['next_invoice_number'] ?? $data['starting_number'] ?? $startingNumber);
            $expected = (int) ($data['expected_next_invoice_number'] ?? $this->nextInvoiceNumber($settings));
            $prefix = trim((string) ($data['invoice_prefix'] ?? $settings->invoice_prefix ?? 'TP-INV'));
            $sequence = $this->references->updateTaxInvoiceNextNumber($prefix, $requested, $expected, $startingNumber);

            unset($data['next_invoice_number'], $data['expected_next_invoice_number'], $data['starting_number']);
            foreach (['quotation', 'proforma'] as $document) {
                foreach (['en', 'ar'] as $language) {
                    $key = "{$document}_terms_{$language}";
                    if (! array_key_exists($key, $data)) {
                        $data[$key] = $settings->{$key} ?? $data["terms_{$language}"] ?? $settings->{"terms_{$language}"} ?? null;
                    }
                }
            }
            $settings->fill(array_merge($data, [
                'invoice_prefix' => $prefix,
                'starting_number' => $sequence['next'],
                'updated_by_user_id' => $actor->id,
            ]))->save();

            $properties = ['settings_id' => 1, 'actor_id' => $actor->id];
            if ($sequence['changed']) {
                $properties['previous_next_number'] = $sequence['previous'];
                $properties['new_next_number'] = $sequence['next'];
            }
            $this->activity->log('invoice_settings.updated', $actor, $settings, $properties);

            return $settings->refresh();
        });
    }

    public function saveFooterBranding(array $data, array $uploads, User $actor): InvoiceSetting
    {
        $branding = app(InvoiceFooterBrandingService::class);
        abort_unless($branding->canManage($actor), 403);

        return DB::transaction(function () use ($branding, $data, $uploads, $actor): InvoiceSetting {
            $settings = InvoiceSetting::query()->lockForUpdate()->find(1) ?? $this->settings();
            $previous = $settings->footer_branding;
            $configuration = $branding->prepare($data, $uploads, $previous, $actor);
            $settings->forceFill(['footer_branding' => $configuration, 'updated_by_user_id' => $actor->id])->save();
            $this->activity->log('invoice_settings.footer_branding_updated', $actor, $settings, [
                'previous_configuration' => $previous, 'configuration' => $configuration, 'actor_id' => $actor->id,
            ]);

            return $settings->refresh();
        });
    }

    public function saveInvoiceStamp(?UploadedFile $upload, bool $showByDefault, User $actor): InvoiceSetting
    {
        $this->authorization->authorize($actor, InvoicePermission::SettingsManage);
        validator(['companyStamp' => $upload], [
            'companyStamp' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2400,max_height=2400'],
        ])->validate();

        return DB::transaction(function () use ($upload, $showByDefault, $actor): InvoiceSetting {
            $settings = InvoiceSetting::query()->lockForUpdate()->find(1);
            if ($settings === null) {
                $settings = $this->settings();
                $settings->save();
            }
            $path = $settings->company_stamp_path;
            if ($upload !== null) {
                $path = 'invoice-stamps/'.Str::uuid().'.'.$upload->guessExtension();
                if ($upload->storeAs('invoice-stamps', basename($path), 'public') !== $path) {
                    throw new \RuntimeException('The company stamp could not be stored.');
                }
            }
            $settings->forceFill([
                'company_stamp_path' => $path,
                'show_stamp_by_default' => $showByDefault,
                'updated_by_user_id' => $actor->id,
            ])->save();
            $this->activity->log('invoice_settings.stamp_updated', $actor, $settings, [
                'company_stamp_path' => $path,
                'show_stamp_by_default' => $showByDefault,
                'actor_id' => $actor->id,
            ]);

            return $settings->refresh();
        });
    }
}
