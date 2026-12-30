<?php

namespace App\Mcp\Servers;

use App\Ai\Agents\HospitalAssistant;
use App\Ai\Tools\AskUserChoice;
use App\Mcp\Tools\BridgedTool;
use Laravel\Ai\Contracts\Tool as AssistantTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Hospital Assistant')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
Tools for the hospital management system (eye hospital): bookings, patients, revenue, treasury, inventory, doctor dues (مستحقات الأطباء) and reports. Data is in Arabic; answer the user in Arabic unless they write in another language.

- Use only figures returned by the tools; never estimate or compute doctor dues yourself — get_doctor_dues and get_doctors_dues_summary return the same figures as the doctor-claims screen.
- Dates are YYYY-MM-DD. Leave from/to empty for the defaults (current month for reports, today for the queue).
- Find a patient with search_patients, then get_patient_history with the file_no. Filter bookings with search_bookings; one booking with get_booking_details.
- IDs (doctor_id, service_id, ins_company_id) come from list_options; never invent them. Doctor tools also accept doctor_name.
- create_booking needs eye_side, a service_id from the same department (optional only for the clinic), and for surgery / lasik a free bed_id from list_options type "beds".
- Tools that change data (create_booking, update_booking_status, create_treasury_entry, record_doctor_payment) are recorded under the token owner's name: confirm the exact details with the user before calling them.
- A result with "truncated": true is cut short — mention the total and suggest narrowing the filters.
- Every tool runs with the token owner's own permissions; a permission error means their account lacks that access.
TEXT)]
class HospitalServer extends Server
{
    /**
     * The assistant's tools, minus the in-app choice popup — an MCP client
     * asks the user itself.
     */
    protected function boot(): void
    {
        $this->tools = collect(HospitalAssistant::allTools())
            ->reject(fn (AssistantTool $tool): bool => $tool instanceof AskUserChoice)
            ->map(fn (AssistantTool $tool): BridgedTool => new BridgedTool($tool))
            ->values()
            ->all();
    }
}
