<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Services\TouristGuide\InquiryMail;
use App\Support\RgDb;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * TouristGuide.ph > Business inquiries > Email (2026-12-29): "Email Ana" on an inquiry (and its
 * address, here and on the list) opens a window that writes to the person from TouristGuide.ph's
 * own mailbox (InquiryMail::mailbox) and shows every email with them so far (InquiryMail::history).
 *
 * The email goes through the Mailbox (MailboxInbox::compose, module "touristguide"): kept in
 * Mailbox > Inbox in the person's conversation for that mailbox, their answer read into it
 * every minute. A "New" inquiry becomes "Contacted".
 */
class RgInquiryEmailController extends Controller
{
    /** GET /resort-guru-inquiries-emails?id= : the mailbox it goes from, and the emails so far. */
    public function history(Request $request)
    {
        $row = $this->inquiry((int) $request->query('id'));
        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Inquiry not found.'], 404);
        }

        $userId = (int) Auth::id();

        return response()->json(['success' => true, 'message' => 'ok', 'data' => [
            'mailbox' => InquiryMail::mailbox($userId),
            'items' => InquiryMail::history($userId, (string) $row->email),
        ]]);
    }

    /** POST /resort-guru-inquiries-email : id, subject, body, cc (optional). */
    public function send(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'subject' => 'required|string|max:500',
            'body' => 'required|string|max:50000',
            'cc' => 'nullable|string|max:1000',
        ], [
            'subject.required' => 'Add a subject.',
            'body.required' => 'Write the email first.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $row = $this->inquiry((int) $request->input('id'));
        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Inquiry not found.'], 404);
        }

        if (!filter_var((string) $row->email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['success' => false, 'message' => 'This inquiry\'s email address is not a valid address.'], 422);
        }

        $userId = (int) Auth::id();
        $mailbox = InquiryMail::mailbox($userId);
        if (!$mailbox['ok']) {
            return response()->json(['success' => false, 'message' => $mailbox['problem'] ?: 'TouristGuide.ph\'s mailbox cannot send yet.'], 422);
        }

        try {
            $result = MailboxInbox::compose($userId, [
                'mailbox' => $mailbox['key'],
                'companyId' => $mailbox['companyId'],
                'to' => (string) $row->email,
                'toName' => (string) $row->contact_name,
                'cc' => (string) $request->input('cc', ''),
                'subject' => (string) $request->input('subject'),
                'body' => (string) $request->input('body'),
                'module' => MailboxInbox::MODULE_TOURISTGUIDE,
                'note' => 'Business inquiry #' . $row->id . ': ' . $row->business_name,
            ]);
        } catch (\Throwable $e) {
            Log::error('[TouristGuide] Emailing business inquiry ' . $row->id . ' failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while sending the email.'], 500);
        }

        if (!$result['ok']) {
            return response()->json(['success' => false, 'message' => $result['message']], 422);
        }

        $status = (string) $row->status;
        if ($status === 'new') {
            // written to: the inquiry is followed up now
            RgDb::table('rg_business_inquiries')->where('id', $row->id)->update([
                'status' => 'contacted',
                'handled_by' => $userId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);
            $status = 'contacted';
        }

        $conversation = $result['conversation'];
        [$label, $color] = RgBusinessInquiriesController::STATUSES[$status] ?? [ucfirst($status), 'secondary'];

        return response()->json([
            'success' => true,
            'message' => $result['message'] . ($status !== $row->status ? ' The inquiry is now Contacted.' : ''),
            'data' => [
                'status' => $status,
                'statusLabel' => $label,
                'statusColor' => $color,
                'conversationUrl' => $conversation ? route('mailbox.index', ['c' => (int) $conversation->id]) : null,
                'items' => InquiryMail::history($userId, (string) $row->email),
            ],
        ]);
    }

    protected function inquiry(int $id): ?object
    {
        if ($id <= 0 || !RgDb::schema()->hasTable('rg_business_inquiries')) {
            return null;
        }

        return RgDb::table('rg_business_inquiries')->where('id', $id)->first();
    }
}
