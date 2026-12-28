<?php

namespace Modules\Admin\Services;

use App\Enums\Department;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Admin\Models\Setting;

/**
 * The hospital details that are safe to publish to unauthenticated visitors.
 * Settings are free text edited by staff, so every value is normalised here.
 */
class PublicProfileService
{
    private const KEYS = [
        'hospital_name',
        'hospital_specialty',
        'hospital_about',
        'hospital_phone',
        'hospital_whatsapp',
        'hospital_email',
        'hospital_address',
        'hospital_map_url',
        'hospital_working_hours',
    ];

    private const DESCRIPTION_LENGTH = 160;

    /** @var Collection<string, string>|null */
    private ?Collection $settings = null;

    /**
     * @return array{about: ?string, phone: ?string, phone_dial: ?string, whatsapp: ?string, email: ?string, address: ?string, map_url: ?string, working_hours: ?string}
     */
    public function contact(): array
    {
        return [
            'about' => $this->text('hospital_about'),
            'phone' => $this->phone(),
            'phone_dial' => $this->phoneDial(),
            'whatsapp' => $this->whatsapp(),
            'email' => $this->text('hospital_email'),
            'address' => $this->text('hospital_address'),
            'map_url' => $this->mapUrl(),
            'working_hours' => $this->text('hospital_working_hours'),
        ];
    }

    /**
     * Departments currently offered, described for patients.
     *
     * @return array<int, array{value: string, label: string, description: string}>
     */
    public function services(): array
    {
        return array_map(fn (array $option): array => [
            'value' => $option['value'],
            'label' => $option['label'],
            'description' => Department::from($option['value'])->publicDescription(),
        ], Department::optionsForEnabledModules());
    }

    /**
     * @return array{title: string, description: string}
     */
    public function seo(): array
    {
        $specialty = $this->text('hospital_specialty');
        $title = Str::squish($this->text('hospital_name') ?? $specialty ?? config('app.name'));

        $description = collect([$title, $specialty, $this->text('hospital_about') ?? $this->text('hospital_address')])
            ->filter()
            ->unique()
            ->implode(' - ');

        return [
            'title' => $title,
            'description' => Str::limit(Str::squish($description), self::DESCRIPTION_LENGTH),
        ];
    }

    private function phone(): ?string
    {
        $phone = $this->text('hospital_phone');

        return $phone === null ? null : $this->toAsciiDigits($phone);
    }

    /**
     * The first number in the free-text phone field, which may list several,
     * reduced to what a tel: link can dial.
     */
    private function phoneDial(): ?string
    {
        $candidates = preg_split('/\s+[-–]\s+|[^\d\s+().\-–]+/u', $this->phone() ?? '');

        foreach ($candidates as $candidate) {
            $number = preg_replace('/[^\d+]/', '', $candidate);

            // Two mobiles separated only by a space or dash: keep the first.
            if (preg_match('/^(01\d{9})\d+$/', $number, $matches)) {
                return $matches[1];
            }

            if (preg_match('/^\+?\d{3,15}$/', $number)) {
                return $number;
            }
        }

        return null;
    }

    /**
     * The number in the digits-only international form wa.me links require,
     * or null when the saved text cannot be a WhatsApp number.
     */
    private function whatsapp(): ?string
    {
        $digits = preg_replace('/\D/', '', $this->toAsciiDigits($this->text('hospital_whatsapp') ?? ''));
        $digits = preg_replace('/^00/', '', $digits);

        // Egyptian mobiles, with or without the country code and leading zero.
        if (preg_match('/^(?:20)?0?(1[0125]\d{8})$/', $digits, $matches)) {
            $digits = '20'.$matches[1];
        }

        return preg_match('/^[1-9]\d{9,14}$/', $digits) ? $digits : null;
    }

    private function mapUrl(): ?string
    {
        $url = $this->text('hospital_map_url');

        return Str::isUrl($url, ['http', 'https']) ? $url : null;
    }

    private function text(string $key): ?string
    {
        $this->settings ??= Setting::query()->whereIn('key', self::KEYS)->pluck('value', 'key');

        $value = trim((string) $this->settings->get($key));

        return $value === '' ? null : $value;
    }

    private function toAsciiDigits(string $value): string
    {
        return strtr($value, array_combine(
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ));
    }
}
