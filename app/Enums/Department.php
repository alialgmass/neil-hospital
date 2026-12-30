<?php

namespace App\Enums;

use Modules\Admin\Enums\SystemModule;

enum Department: string
{
    case Clinic = 'clinic';
    case Labs = 'labs';
    case Surgery = 'surgery';
    case Lasik = 'lasik';
    case Laser = 'laser';
    case Pentacam = 'pentacam';

    public function label(): string
    {
        return match ($this) {
            self::Clinic => 'العيادة',
            self::Labs => 'الفحوصات',
            self::Surgery => 'العمليات',
            self::Lasik => 'الليزك',
            self::Laser => 'الليزر',
            self::Pentacam => 'البنتكام',
        };
    }

    /** Plain-language description shown to patients on the public landing page. */
    public function publicDescription(): string
    {
        return match ($this) {
            self::Clinic => 'الكشف على العين وقياس النظر ومتابعة الحالة مع الطبيب.',
            self::Labs => 'فحوصات العين التي يطلبها الطبيب للمساعدة في التشخيص والمتابعة.',
            self::Surgery => 'عمليات العيون التي يحددها الطبيب بعد الكشف والفحوصات.',
            self::Lasik => 'تصحيح عيوب الإبصار بالليزر بعد التأكد من ملاءمة العين للإجراء.',
            self::Laser => 'جلسات ليزر لعلاج بعض حالات العين حسب ما يقرره الطبيب.',
            self::Pentacam => 'تصوير القرنية وقياس سمكها وشكلها، ويُطلب غالبًا قبل تصحيح الإبصار.',
        };
    }

    /** Departments whose bookings open a case on an operations screen. */
    public function isOperation(): bool
    {
        return in_array($this, [self::Surgery, self::Lasik, self::Laser], true);
    }

    /** Operations performed on an OR bed. */
    public function usesBeds(): bool
    {
        return in_array($this, [self::Surgery, self::Lasik], true);
    }

    /**
     * The system module that owns this department. Every department value is
     * also a {@see SystemModule} value, so the mapping is a direct lookup.
     */
    public function module(): SystemModule
    {
        return SystemModule::from($this->value);
    }

    /**
     * Selectable department options whose owning module is currently enabled,
     * shaped for the frontend department pickers (booking + doctors screens).
     * This is the single source of truth the Vue components read from — they
     * must not maintain their own department lists.
     *
     * @return array<int, array{value: string, label: string, module: string}>
     */
    public static function optionsForEnabledModules(): array
    {
        return array_values(array_map(
            fn (self $dept): array => [
                'value' => $dept->value,
                'label' => $dept->label(),
                'module' => $dept->module()->value,
            ],
            array_filter(
                self::cases(),
                fn (self $dept): bool => $dept->module()->isEnabled(),
            ),
        ));
    }
}
