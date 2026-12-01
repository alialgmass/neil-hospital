<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Modules\Inventory\Actions\ApplyStockTakeSheetAction;

/**
 * Makes the store match the physical stock-take sheet
 * «اصناف المخزن بالسيستم» (جرد الأصناف — مركز النيل الدولي للعيون):
 *
 * - each sheet section becomes a store category (created when missing);
 * - each row becomes an active stock line (product + expiry) at its counted
 *   quantity, through one stock-take adjustment (ADJ permit);
 * - every other stock line, lenses included, is zeroed and deactivated.
 *
 * Expiry is month/year on the sheet, stored as the 1st of that month. Rows
 * with two expiry dates take the earliest and keep the full text in notes.
 *
 * Legacy inventory tables may be MyISAM — back up the database first. The
 * action is idempotent, so a re-run after a partial failure converges.
 */
return new class extends Migration
{
    /** @var list<array{no: int, section: string, name: string, qty: int|float, unit?: string, expiry_date: ?string, notes: ?string}> */
    private const ROWS = [
        ['no' => 1, 'section' => 'قطرات وأدوية العيون', 'name' => 'فلاموفيناك', 'qty' => 198, 'expiry_date' => '2028-08-01', 'notes' => null],
        ['no' => 2, 'section' => 'قطرات وأدوية العيون', 'name' => 'باى بروفينيد', 'qty' => 100, 'expiry_date' => '2028-08-01', 'notes' => null],
        ['no' => 3, 'section' => 'قطرات وأدوية العيون', 'name' => 'بريموكوما', 'qty' => 54, 'expiry_date' => '2028-04-01', 'notes' => null],
        ['no' => 4, 'section' => 'قطرات وأدوية العيون', 'name' => 'قطره سانوليفوكس', 'qty' => 199, 'expiry_date' => '2027-12-01', 'notes' => null],
        ['no' => 5, 'section' => 'قطرات وأدوية العيون', 'name' => 'ادىلوكس', 'qty' => 192, 'expiry_date' => '2029-08-01', 'notes' => null],
        ['no' => 6, 'section' => 'قطرات وأدوية العيون', 'name' => 'ديكسافلوكس', 'qty' => 86, 'expiry_date' => '2028-03-01', 'notes' => null],
        ['no' => 7, 'section' => 'قطرات وأدوية العيون', 'name' => 'سالكودرين', 'qty' => 128, 'expiry_date' => '2027-07-01', 'notes' => null],
        ['no' => 8, 'section' => 'قطرات وأدوية العيون', 'name' => 'باي الكوفان', 'qty' => 14, 'expiry_date' => '2029-07-01', 'notes' => null],
        ['no' => 9, 'section' => 'قطرات وأدوية العيون', 'name' => 'هاي فريش', 'qty' => 223, 'expiry_date' => '2029-03-01', 'notes' => null],
        ['no' => 10, 'section' => 'قطرات وأدوية العيون', 'name' => 'سيليكون 1000', 'qty' => 12, 'expiry_date' => '2027-10-01', 'notes' => null],
        ['no' => 11, 'section' => 'قطرات', 'name' => 'بينوكس', 'qty' => 45, 'expiry_date' => '2028-07-01', 'notes' => null],
        ['no' => 12, 'section' => 'قطرات', 'name' => 'أوكيوكاربين', 'qty' => 17, 'expiry_date' => '2027-04-01', 'notes' => null],
        ['no' => 13, 'section' => 'قطرات', 'name' => 'سيكلوفرين', 'qty' => 34, 'expiry_date' => '2028-12-01', 'notes' => null],
        ['no' => 14, 'section' => 'التخدير', 'name' => 'كيتولاك', 'qty' => 25, 'expiry_date' => '2027-11-01', 'notes' => null],
        ['no' => 15, 'section' => 'التخدير', 'name' => 'نالوفين', 'qty' => 10, 'expiry_date' => '2028-03-01', 'notes' => null],
        ['no' => 16, 'section' => 'التخدير', 'name' => 'كابرون', 'qty' => 18, 'expiry_date' => '2028-02-01', 'notes' => null],
        ['no' => 17, 'section' => 'التخدير', 'name' => 'أتروبين', 'qty' => 125, 'expiry_date' => '2029-09-01', 'notes' => null],
        ['no' => 18, 'section' => 'التخدير', 'name' => 'أدرينالين', 'qty' => 102, 'expiry_date' => '2027-04-01', 'notes' => 'صلاحية: 4 / 1 — 2027 / 2028'],
        ['no' => 19, 'section' => 'التخدير', 'name' => 'كتالار', 'qty' => 7, 'expiry_date' => '2029-03-01', 'notes' => null],
        ['no' => 20, 'section' => 'التخدير', 'name' => 'ميدازولام', 'qty' => 3, 'expiry_date' => '2028-11-01', 'notes' => null],
        ['no' => 21, 'section' => 'التخدير', 'name' => 'نيوستجمين', 'qty' => 20, 'expiry_date' => '2027-09-01', 'notes' => 'صلاحية: 9 / 10 — 2027 / 2029'],
        ['no' => 22, 'section' => 'التخدير', 'name' => 'فورتام', 'qty' => 27, 'expiry_date' => '2028-06-01', 'notes' => null],
        ['no' => 23, 'section' => 'أدوية', 'name' => 'جارامايسين', 'qty' => 28, 'expiry_date' => '2029-08-01', 'notes' => null],
        ['no' => 24, 'section' => 'أدوية', 'name' => 'ديكساميثازون', 'qty' => 305, 'expiry_date' => '2028-09-01', 'notes' => null],
        ['no' => 25, 'section' => 'مستلزمات', 'name' => 'كمامة رباط', 'qty' => 9, 'expiry_date' => null, 'notes' => null],
        ['no' => 26, 'section' => 'مستلزمات', 'name' => 'كمامة أستك', 'qty' => 4, 'expiry_date' => null, 'notes' => null],
        ['no' => 27, 'section' => 'مستلزمات', 'name' => 'مرهم', 'qty' => 20, 'expiry_date' => '2028-08-01', 'notes' => null],
        ['no' => 28, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 3', 'qty' => 30, 'expiry_date' => '2024-09-01', 'notes' => null],
        ['no' => 29, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 3.5', 'qty' => 55, 'expiry_date' => '2028-10-01', 'notes' => null],
        ['no' => 30, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 4', 'qty' => 10, 'expiry_date' => '2024-03-01', 'notes' => null],
        ['no' => 31, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 5', 'qty' => 19, 'expiry_date' => '2030-07-01', 'notes' => null],
        ['no' => 32, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 5.5', 'qty' => 22, 'expiry_date' => '2029-10-01', 'notes' => null],
        ['no' => 33, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 6', 'qty' => 11, 'expiry_date' => '2029-08-01', 'notes' => null],
        ['no' => 34, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 6.5', 'qty' => 15, 'expiry_date' => '2028-05-01', 'notes' => null],
        ['no' => 35, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 7', 'qty' => 8, 'expiry_date' => '2027-10-01', 'notes' => null],
        ['no' => 36, 'section' => 'مستلزمات', 'name' => 'أنبوبة حنجرية 7.5', 'qty' => 8, 'expiry_date' => '2027-10-01', 'notes' => null],
        ['no' => 37, 'section' => 'مستلزمات', 'name' => 'استرة أخضر', 'qty' => 50, 'expiry_date' => null, 'notes' => null],
        ['no' => 38, 'section' => 'مستلزمات', 'name' => 'استرة برتقالي', 'qty' => 15, 'expiry_date' => null, 'notes' => null],
        ['no' => 39, 'section' => 'مستلزمات', 'name' => 'أوفر شوز', 'qty' => 28, 'expiry_date' => null, 'notes' => null],
        ['no' => 40, 'section' => 'مستلزمات', 'name' => 'اوفر هيد', 'qty' => 39, 'expiry_date' => null, 'notes' => null],
        ['no' => 41, 'section' => 'مستلزمات', 'name' => 'اوفرهيد طبيب', 'qty' => 25, 'expiry_date' => null, 'notes' => null],
        ['no' => 42, 'section' => 'مستلزمات', 'name' => 'بيتادين أحمر', 'qty' => 5, 'expiry_date' => null, 'notes' => null],
        ['no' => 43, 'section' => 'مستلزمات', 'name' => 'بيتادين أزرق', 'qty' => 0, 'expiry_date' => null, 'notes' => null],
        ['no' => 44, 'section' => 'مستلزمات', 'name' => 'كحول', 'qty' => 12, 'expiry_date' => null, 'notes' => 'صلاحية غير مكتملة: شهر 9 / سنة —'],
        ['no' => 45, 'section' => 'مستلزمات', 'name' => 'إستريلم', 'qty' => 33, 'expiry_date' => '2029-04-01', 'notes' => null],
        ['no' => 46, 'section' => 'قطرات', 'name' => 'قطره بيرموليرج', 'qty' => 7, 'expiry_date' => '2027-07-01', 'notes' => null],
        ['no' => 47, 'section' => 'مستلزمات العمليات', 'name' => 'ميتوميسين', 'qty' => 6, 'expiry_date' => '2027-03-01', 'notes' => null],
        ['no' => 48, 'section' => 'قطرات', 'name' => 'ديكسا جلوب', 'qty' => 3, 'expiry_date' => '2028-08-01', 'notes' => null],
        ['no' => 49, 'section' => 'مستلزمات العمليات', 'name' => 'مشرط ليزك', 'qty' => 80, 'expiry_date' => '2031-06-01', 'notes' => null],
        ['no' => 50, 'section' => 'مستلزمات العمليات', 'name' => 'إسبونج ليزك', 'qty' => 126, 'expiry_date' => '2021-05-01', 'notes' => null],
        ['no' => 51, 'section' => 'الخيوط', 'name' => 'خيط 5/0', 'qty' => 12, 'expiry_date' => '2020-12-01', 'notes' => 'مُعلَّم × في الجرد'],
        ['no' => 52, 'section' => 'الخيوط', 'name' => 'خيط 6/0', 'qty' => 36, 'expiry_date' => '2028-12-01', 'notes' => null],
        ['no' => 53, 'section' => 'الخيوط', 'name' => 'خيط 7/0', 'qty' => 24, 'expiry_date' => '2028-10-01', 'notes' => null],
        ['no' => 54, 'section' => 'الخيوط', 'name' => 'خيط 8/0', 'qty' => 12, 'expiry_date' => '2021-09-01', 'notes' => 'مُعلَّم × في الجرد'],
        ['no' => 55, 'section' => 'الخيوط', 'name' => 'خيط 10/0', 'qty' => 12, 'expiry_date' => '2029-09-01', 'notes' => 'مُعلَّم × في الجرد'],
        ['no' => 56, 'section' => 'مستلزمات العمليات', 'name' => 'كريستنت', 'qty' => 20, 'expiry_date' => '2027-04-01', 'notes' => 'صلاحية: 4 / 7 — 2027'],
        ['no' => 57, 'section' => 'مستلزمات العمليات', 'name' => 'كيراتوم', 'qty' => 65, 'expiry_date' => '2031-06-01', 'notes' => null],
        ['no' => 58, 'section' => 'مستلزمات العمليات', 'name' => 'MVR', 'qty' => 45, 'expiry_date' => '2031-07-01', 'notes' => null],
        ['no' => 59, 'section' => 'مستلزمات العمليات', 'name' => 'شاش عمليات', 'qty' => 258, 'expiry_date' => '2029-10-01', 'notes' => null],
        ['no' => 60, 'section' => 'مستلزمات العمليات', 'name' => 'شاش ليزك', 'qty' => 60, 'expiry_date' => '2027-11-01', 'notes' => null],
        ['no' => 61, 'section' => 'مستلزمات العمليات', 'name' => 'جوانتي 8', 'qty' => 400, 'expiry_date' => '2021-01-01', 'notes' => null],
        ['no' => 62, 'section' => 'مستلزمات العمليات', 'name' => 'جوانتي 7', 'qty' => 250, 'expiry_date' => '2021-02-01', 'notes' => null],
        ['no' => 63, 'section' => 'مستلزمات العمليات', 'name' => 'جوانتي 7.5', 'qty' => 200, 'expiry_date' => '2021-02-01', 'notes' => null],
        ['no' => 64, 'section' => 'مستلزمات العمليات', 'name' => 'جوانتي Latex', 'qty' => 4, 'expiry_date' => '2020-09-01', 'notes' => null],
        ['no' => 65, 'section' => 'مستلزمات العمليات', 'name' => 'ميثيل', 'qty' => 65, 'expiry_date' => '2027-07-01', 'notes' => null],
        ['no' => 66, 'section' => 'غرفة العمليات', 'name' => 'إيزوفلوران', 'qty' => 400, 'unit' => 'ml', 'expiry_date' => '2030-07-01', 'notes' => 'الكمية بالجرد: 400سم'],
        ['no' => 67, 'section' => 'غرفة العمليات', 'name' => 'بروبوفور', 'qty' => 15, 'expiry_date' => '2028-05-01', 'notes' => null],
        ['no' => 68, 'section' => 'غرفة العمليات', 'name' => 'هايلز', 'qty' => 30, 'expiry_date' => '2028-06-01', 'notes' => null],
        ['no' => 69, 'section' => 'غرفة العمليات', 'name' => 'صبغة تريبان', 'qty' => 5, 'expiry_date' => '2029-01-01', 'notes' => null],
        ['no' => 70, 'section' => 'غرفة العمليات', 'name' => 'كارباكول', 'qty' => 30, 'expiry_date' => '2029-01-01', 'notes' => null],
        ['no' => 71, 'section' => 'غرفة العمليات', 'name' => 'صبغة فلورسين', 'qty' => 60, 'unit' => 'ampoule', 'expiry_date' => '2028-07-01', 'notes' => null],
        ['no' => 72, 'section' => 'غرفة العمليات', 'name' => 'سيليكون 5000', 'qty' => 7, 'expiry_date' => '2027-10-01', 'notes' => null],
        ['no' => 73, 'section' => 'غرفة العمليات', 'name' => 'صبغة شبكية', 'qty' => 8, 'expiry_date' => '2028-02-01', 'notes' => null],
        ['no' => 74, 'section' => 'غرفة العمليات', 'name' => 'ديكالين', 'qty' => 7, 'expiry_date' => null, 'notes' => null],
        ['no' => 75, 'section' => 'غرفة العمليات', 'name' => 'إبيرليفان', 'qty' => 62, 'expiry_date' => '2029-06-01', 'notes' => null],
        ['no' => 76, 'section' => 'غرفة العمليات', 'name' => 'أنبوبة دمعية', 'qty' => 25, 'expiry_date' => '2030-09-01', 'notes' => null],
        ['no' => 77, 'section' => 'غرفة العمليات', 'name' => 'ايديسين', 'qty' => 5, 'expiry_date' => '2029-02-01', 'notes' => null],
        ['no' => 78, 'section' => 'غرفة العمليات', 'name' => 'غطاء عين', 'qty' => 10, 'expiry_date' => null, 'notes' => null],
        ['no' => 79, 'section' => 'غرفة العمليات', 'name' => 'كورة صناعية', 'qty' => 45, 'expiry_date' => null, 'notes' => null],
        ['no' => 80, 'section' => 'غرفة العمليات', 'name' => 'شكاكة سكر', 'qty' => 1, 'unit' => 'box', 'expiry_date' => '2030-11-01', 'notes' => null],
        ['no' => 81, 'section' => 'غرفة العمليات', 'name' => 'مشرط 11', 'qty' => 300, 'expiry_date' => '2029-01-01', 'notes' => null],
        ['no' => 82, 'section' => 'غرفة العمليات', 'name' => 'مشرط 15', 'qty' => 200, 'expiry_date' => '2029-03-01', 'notes' => null],
        ['no' => 83, 'section' => 'غرفة العمليات', 'name' => 'تنشنج رينج', 'qty' => 0, 'expiry_date' => null, 'notes' => 'صلاحية غير مكتملة: شهر — / سنة 2027'],
        ['no' => 84, 'section' => 'غرفة العمليات', 'name' => 'صبغه فلورسين باكيت', 'qty' => 90, 'expiry_date' => null, 'notes' => null],
        ['no' => 85, 'section' => 'غرفة العمليات', 'name' => 'محلول منيتول 20%', 'qty' => 3, 'expiry_date' => '2028-04-01', 'notes' => null],
        ['no' => 86, 'section' => 'غرفة العمليات', 'name' => 'ماركين', 'qty' => 70, 'expiry_date' => '2029-07-01', 'notes' => null],
        ['no' => 87, 'section' => 'غرفة العمليات', 'name' => 'زيلوكين', 'qty' => 65, 'expiry_date' => '2028-05-01', 'notes' => null],
        ['no' => 88, 'section' => 'مستلزمات العمليات', 'name' => 'جون طبيب', 'qty' => 918, 'expiry_date' => null, 'notes' => null],
        ['no' => 89, 'section' => 'مستلزمات العمليات', 'name' => 'اوبسايد', 'qty' => 1540, 'expiry_date' => null, 'notes' => null],
        ['no' => 90, 'section' => 'مستلزمات العمليات', 'name' => 'فوطة خفيفة', 'qty' => 4352, 'expiry_date' => null, 'notes' => null],
        ['no' => 91, 'section' => 'مستلزمات العمليات', 'name' => 'فوطة ليزك', 'qty' => 162, 'expiry_date' => null, 'notes' => null],
        ['no' => 92, 'section' => 'مستلزمات العمليات', 'name' => 'جون مريض', 'qty' => 794, 'expiry_date' => null, 'notes' => null],
        ['no' => 93, 'section' => 'مستلزمات العمليات', 'name' => 'فوطة ثقيلة', 'qty' => 42, 'expiry_date' => null, 'notes' => null],
        ['no' => 94, 'section' => 'مستلزمات العمليات', 'name' => 'رينجر', 'qty' => 140, 'expiry_date' => null, 'notes' => null],
        ['no' => 95, 'section' => 'مستلزمات العمليات', 'name' => 'كارتج', 'qty' => 348, 'expiry_date' => null, 'notes' => null],
        ['no' => 96, 'section' => 'مستلزمات العمليات', 'name' => 'سرنجة 1 سم', 'qty' => 39, 'expiry_date' => null, 'notes' => null],
        ['no' => 97, 'section' => 'مستلزمات العمليات', 'name' => 'سرنجة 3 سم', 'qty' => 1700, 'expiry_date' => null, 'notes' => null],
        ['no' => 98, 'section' => 'مستلزمات العمليات', 'name' => 'سرنجة 5 سم', 'qty' => 1600, 'expiry_date' => null, 'notes' => null],
        ['no' => 99, 'section' => 'مستلزمات العمليات', 'name' => 'سرنجة 10 سم', 'qty' => 594, 'expiry_date' => null, 'notes' => null],
        ['no' => 100, 'section' => 'مستلزمات العمليات', 'name' => 'بلاستر', 'qty' => 10, 'expiry_date' => null, 'notes' => null],
        ['no' => 101, 'section' => 'مستلزمات العمليات', 'name' => 'قلم ماركر', 'qty' => 85, 'expiry_date' => null, 'notes' => null],
        ['no' => 102, 'section' => 'مستلزمات العمليات', 'name' => 'جهاز محاليل', 'qty' => 315, 'expiry_date' => null, 'notes' => null],
        ['no' => 103, 'section' => 'مستلزمات العمليات', 'name' => 'كانيولا صفراء', 'qty' => 242, 'expiry_date' => null, 'notes' => null],
        ['no' => 104, 'section' => 'مستلزمات العمليات', 'name' => 'كانيولا زرقاء', 'qty' => 100, 'expiry_date' => null, 'notes' => null],
        ['no' => 105, 'section' => 'مستلزمات العمليات', 'name' => 'كانيولا بنفسجي', 'qty' => 180, 'expiry_date' => null, 'notes' => null],
        ['no' => 106, 'section' => 'مستلزمات العمليات', 'name' => 'كانيولا بمبي', 'qty' => 84, 'expiry_date' => null, 'notes' => null],
    ];

    public function up(): void
    {
        // RefreshDatabase runs every migration — keep the sheet out of test databases.
        if (app()->runningUnitTests()) {
            return;
        }

        try {
            app(ApplyStockTakeSheetAction::class)->execute(self::ROWS, 'جرد الأصناف — اصناف المخزن بالسيستم');
        } catch (Throwable $e) {
            Log::warning('Store stock-take sheet could not be applied: '.$e->getMessage(), ['exception' => $e]);

            throw $e;
        }
    }

    public function down(): void
    {
        // Data repair — reverse it with a new stock-take.
    }
};
