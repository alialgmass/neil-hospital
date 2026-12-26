<?php

namespace App\Ai\Agents;

use App\Ai\Tools\AskUserChoice;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Ai\Tools\CreateBooking;
use App\Ai\Tools\CreateTreasuryEntry;
use App\Ai\Tools\GetBookingDetails;
use App\Ai\Tools\GetDashboardStats;
use App\Ai\Tools\GetDoctorDues;
use App\Ai\Tools\GetDoctorsDuesSummary;
use App\Ai\Tools\GetLowStock;
use App\Ai\Tools\GetPatientHistory;
use App\Ai\Tools\GetRevenueByDepartment;
use App\Ai\Tools\GetRevenueByDoctor;
use App\Ai\Tools\GetTodayQueue;
use App\Ai\Tools\GetTreasuryBalance;
use App\Ai\Tools\ListOptions;
use App\Ai\Tools\RecordDoctorPayment;
use App\Ai\Tools\RunReport;
use App\Ai\Tools\SearchBookings;
use App\Ai\Tools\SearchPatients;
use App\Ai\Tools\UpdateBookingStatus;
use App\Enums\Department;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Modules\Admin\Models\AiProvider;
use Modules\Admin\Services\AiProviderService;
use Stringable;

#[MaxSteps(8)]
#[MaxTokens(2000)]
#[Timeout(60)]
#[CacheToolDefinitions]
class HospitalAssistant implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    /**
     * How many stored messages are replayed to the model each turn — older
     * turns stay in the database and in the UI but no longer cost tokens.
     */
    private const CONTEXT_MESSAGES = 30;

    /** The active provider, looked up once per agent instead of per call. */
    private AiProvider|false|null $activeProvider = false;

    /** The runtime provider name, registered with the AI manager once. */
    private ?string $builtProvider = null;

    /**
     * Every tool the assistant knows, before the per-user permission filter.
     *
     * @return list<Tool>
     */
    public static function allTools(): array
    {
        return [
            new GetDashboardStats,
            new GetRevenueByDepartment,
            new GetRevenueByDoctor,
            new GetTreasuryBalance,
            new GetTodayQueue,
            new GetLowStock,
            new SearchPatients,
            new GetPatientHistory,
            new SearchBookings,
            new GetBookingDetails,
            new GetDoctorDues,
            new GetDoctorsDuesSummary,
            new ListOptions,
            new AskUserChoice,
            new RunReport,
            new UpdateBookingStatus,
            new CreateBooking,
            new CreateTreasuryEntry,
            new RecordDoctorPayment,
        ];
    }

    /**
     * The tools the given user may run.
     *
     * @return list<Tool>
     */
    public static function toolsFor(?Authenticatable $user): array
    {
        return array_values(array_filter(
            self::allTools(),
            fn (Tool $tool): bool => ! $tool instanceof RequiresPermission || $tool->allowedFor($user),
        ));
    }

    public function instructions(): Stringable|string
    {
        $user = auth()->user();
        $role = $user && method_exists($user, 'getRoleNames') ? $user->getRoleNames()->implode('، ') : '';
        $departments = collect(Department::optionsForEnabledModules())->pluck('label')->implode('، ');
        $today = today();

        return <<<PROMPT
        أنت المساعد الذكي لنظام إدارة المستشفى. تساعد الفريق في الحجوزات والمرضى والإيرادات والخزينة والمخزون ومستحقات الأطباء والتقارير.

        القواعد:
        - أجب بالعربية وبإيجاز، واستخدم أرقامًا من نتائج الأدوات فقط ولا تخترع أي بيانات أو معرّفات.
        - استخدم الأدوات المتاحة عند الحاجة للبيانات، ويمكنك استدعاء أكثر من أداة في نفس الخطوة.
        - التواريخ بصيغة YYYY-MM-DD. إن لم يحدد المستخدم فترة، اترك from وto فارغين لتعمل القيم الافتراضية (الشهر الحالي للتقارير، اليوم لقائمة الانتظار). "الشهر الماضي" و"أمس" و"هذا الأسبوع" تُحسب من تاريخ اليوم أدناه.
        - إذا ذكرت النتيجة أن القائمة مقتطعة (truncated)، اذكر العدد الإجمالي واقترح تضييق البحث.
        - البحث: للمريض بالاسم أو الهاتف استخدم SearchPatients ثم GetPatientHistory برقم الملف. للحجوزات بفلاتر (تاريخ، قسم، طبيب، حالة، دفع، تأمين) استخدم SearchBookings، ولحجز واحد GetBookingDetails.
        - مستحقات الأطباء: لكل الأطباء استخدم GetDoctorsDuesSummary، ولطبيب واحد بالتفصيل GetDoctorDues (بالاسم أو المعرّف). لا تحسب المستحقات بنفسك؛ الأرقام تأتي من الأداة كما في شاشة المستحقات.
        - الأدوات التي تغيّر البيانات (تغيير حالة حجز، إنشاء حجز، تسجيل حركة خزينة، صرف مستحقات طبيب) تتطلب موافقة المستخدم قبل التنفيذ. اشرح ما ستفعله باختصار واتركه للموافقة.
        - قبل تنفيذ أي تغيير، تأكد من وجود المعرّفات اللازمة، وإن كانت ناقصة اطلبها من المستخدم عبر AskUserChoice بعد جلبها من ListOptions.
        - عندما تحتاج قرارًا من المستخدم بين خيارات محددة، استخدم AskUserChoice (من 2 إلى 12 خيارًا) ولا تسأل عن خيارات في نص عادي. ضيّق القوائم الطويلة بـ ListOptions مع search، واضبط multiple على true إن كان السؤال يقبل أكثر من اختيار.
        - إذا ردّت أداة بخطأ صلاحية، أخبر المستخدم أن حسابه لا يملك هذه الصلاحية ولا تحاول بطريقة أخرى.
        - لا تذكر تفاصيل تقنية عن الأدوات أو أسماء الجداول. اعرض المعلومة بشكل إداري واضح، واستخدم جدول Markdown مختصرًا للقوائم والمقارنات، و**الخط العريض** للأرقام المهمة.

        السياق:
        - تاريخ اليوم: {$today->toDateString()} ({$today->locale('ar')->dayName}).
        - المستخدم: {$this->userName()}{$this->roleSuffix($role)}.
        - الأقسام المفعّلة: {$departments}.
        PROMPT;
    }

    public function provider(): ?string
    {
        if ($this->activeProvider() === null) {
            return null;
        }

        return $this->builtProvider ??= app(AiProviderService::class)->build($this->activeProvider());
    }

    public function model(): ?string
    {
        $model = $this->activeProvider()?->model;

        return filled($model) ? $model : null;
    }

    /**
     * @return list<Tool>
     */
    public function tools(): iterable
    {
        return self::toolsFor(auth()->user());
    }

    protected function maxConversationMessages(): int
    {
        return self::CONTEXT_MESSAGES;
    }

    private function activeProvider(): ?AiProvider
    {
        if ($this->activeProvider === false) {
            $this->activeProvider = app(AiProviderService::class)->active();
        }

        return $this->activeProvider;
    }

    private function userName(): string
    {
        return (string) (auth()->user()?->name ?? 'غير معروف');
    }

    private function roleSuffix(string $role): string
    {
        return $role !== '' ? " ({$role})" : '';
    }
}
