<?php

namespace Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Booking\Models\Booking;
use Modules\Inventory\Actions\CreateItemSalesInvoiceAction;
use Modules\Inventory\Http\Requests\StoreItemSalesInvoiceRequest;
use Modules\Inventory\Models\ItemSalesInvoice;

class ItemSalesInvoiceController extends Controller
{
    public function __construct(
        private readonly CreateItemSalesInvoiceAction $createAction,
    ) {}

    /**
     * Sales invoices now live in the store screen's sales tab.
     */
    public function index(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'search' => 'nullable|string|max:100',
        ]);

        return redirect()->route('inventory.index', array_filter([
            'tab' => 'sales',
            's_from' => $validated['from'] ?? null,
            's_to' => $validated['to'] ?? null,
            's_search' => $validated['search'] ?? null,
        ]));
    }

    public function store(StoreItemSalesInvoiceRequest $request): RedirectResponse
    {
        $invoice = $this->createAction->execute(
            $request->safe()->except('items'),
            $request->validated('items'),
        );

        return redirect()
            ->route('item-sales.show', $invoice->id)
            ->with('success', "تم إصدار فاتورة البيع رقم {$invoice->invoice_no}.");
    }

    /**
     * Customer lookup for the sales invoice form: booked patients first, then past invoice customers.
     */
    public function searchCustomers(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        if ($term === '') {
            return response()->json([]);
        }

        $patients = Booking::query()
            ->where('patient_name', 'like', "%{$term}%")
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['file_no', 'patient_name', 'patient_phone'])
            ->map(fn (Booking $booking) => [
                'customer_name' => $booking->patient_name,
                'customer_phone' => $booking->patient_phone,
                'file_no' => $booking->file_no,
            ]);

        $pastCustomers = ItemSalesInvoice::query()
            ->where('customer_name', 'like', "%{$term}%")
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['customer_name', 'customer_phone', 'file_no'])
            ->map(fn (ItemSalesInvoice $invoice) => [
                'customer_name' => $invoice->customer_name,
                'customer_phone' => $invoice->customer_phone,
                'file_no' => $invoice->file_no,
            ]);

        $customers = $patients
            ->concat($pastCustomers)
            ->unique(fn (array $customer) => $customer['file_no'] ?: $customer['customer_name'])
            ->take(10)
            ->values();

        return response()->json($customers);
    }

    public function show(string $id): Response
    {
        return Inertia::render('inventory/ItemSalesInvoicePrint', [
            'invoice' => ItemSalesInvoice::with(['items', 'creator:id,name'])->findOrFail($id),
        ]);
    }
}
