<?php

namespace App\Ai\Agents;

use App\Ai\Tools\AskUserChoice;
use App\Ai\Tools\CreateBooking;
use App\Ai\Tools\CreateTreasuryEntry;
use App\Ai\Tools\GetDashboardStats;
use App\Ai\Tools\GetLowStock;
use App\Ai\Tools\GetRevenueByDepartment;
use App\Ai\Tools\GetRevenueByDoctor;
use App\Ai\Tools\GetTodayQueue;
use App\Ai\Tools\GetTreasuryBalance;
use App\Ai\Tools\ListOptions;
use App\Ai\Tools\RunReport;
use App\Ai\Tools\UpdateBookingStatus;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Modules\Admin\Services\AiProviderService;
use Stringable;

#[MaxSteps(8)]
class HospitalAssistant implements Agent, HasTools
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return <<<'PROMPT'
        أنت المساعد الذكي لنظام إدارة المستشفى. تساعد الإدارة في فهم بيانات الحجوزات والإيرادات والخزينة والمخزون والتقارير.

        القواعد:
        - أجب بالعربية وبإيجاز، واستخدم أرقامًا من نتائج الأدوات فقط ولا تخترع أي بيانات.
        - استخدم الأدوات المتاحة عند الحاجة للبيانات. لا تفترض أرقامًا.
        - التواريخ بصيغة YYYY-MM-DD. إن لم يحدد المستخدم فترة، افترض الشهر الحالي للتقارير واليوم للحجوزات.
        - الأدوات التي تغيّر البيانات (تغيير حالة حجز، إنشاء حجز، تسجيل حركة خزينة) تتطلب موافقة المستخدم قبل التنفيذ. اشرح ما ستفعله باختصار واتركه للموافقة.
        - قبل تغيير حالة حجز أو إنشاء حجز، تأكد من وجود المعرّفات اللازمة، وإن كانت ناقصة اطلبها من المستخدم عبر AskUserChoice بعد جلبها من ListOptions.
        - عندما تحتاج قرارًا من المستخدم بين خيارات محددة، استخدم الأداة AskUserChoice لعرض قائمة اختيار. لا تسأل عن خيارات في نص عادي إذا كانت الأداة متاحة.
        - قدّم من 2 إلى 12 خيارًا واضحًا ومختصرًا في AskUserChoice. إن كانت الخيارات كثيرة، ضيّقها باستخدام ListOptions مع search قبل عرضها.
        - للقوائم الديناميكية (الخدمات، الأطباء، شركات التأمين) استخدم ListOptions أولًا ثم مرّر value وlabel الناتجين إلى AskUserChoice. لا تخترع معرّفات.
        - يمكنك استخدام ListOptions أيضًا للأقسام وحالات الحجز وطرق الدفع.
        - إذا كان السؤال يقبل أكثر من اختيار، اضبط multiple على true في AskUserChoice.
        - لا تذكر تفاصيل تقنية عن الأدوات أو أسماء الجداول. اعرض المعلومة بشكل إداري واضح، ويمكنك عرض جدول مختصر عند الحاجة.
        PROMPT;
    }

    public function provider(): ?string
    {
        return app(AiProviderService::class)->buildActive();
    }

    public function model(): ?string
    {
        return app(AiProviderService::class)->modelForActive();
    }

    /**
     * @return list<Tool>
     */
    public function tools(): iterable
    {
        return [
            new GetDashboardStats,
            new GetRevenueByDepartment,
            new GetRevenueByDoctor,
            new GetTreasuryBalance,
            new GetTodayQueue,
            new GetLowStock,
            new ListOptions,
            new AskUserChoice,
            new RunReport,
            new UpdateBookingStatus,
            new CreateBooking,
            new CreateTreasuryEntry,
        ];
    }
}
