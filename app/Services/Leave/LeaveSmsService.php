<?php

namespace App\Services\Leave;

use Illuminate\Support\Facades\Log;

/**
 * Leave SMS notifications.
 *
 * Kept as a safe implementation so queued leave listeners/jobs can resolve
 * this class. If leave models/tables are unavailable, methods no-op and log.
 */
class LeaveSmsService
{
    public function sendRequestSubmitted($leaveRequest): void
    {
        $this->safeSend('request_submitted', $leaveRequest);
    }

    public function sendRequestApproved($leaveRequest): void
    {
        $this->safeSend('request_approved', $leaveRequest);
    }

    public function sendRequestRejected($leaveRequest): void
    {
        $this->safeSend('request_rejected', $leaveRequest);
    }

    public function sendRequestReturned($leaveRequest): void
    {
        $this->safeSend('request_returned', $leaveRequest);
    }

    public function sendPendingApprovalReminder($leaveRequest, $approver = null): void
    {
        $this->safeSend('pending_approval', $leaveRequest, $approver);
    }

    protected function safeSend(string $type, $leaveRequest, $recipient = null): void
    {
        try {
            Log::info('LeaveSmsService: notification skipped/logged', [
                'type' => $type,
                'leave_request_id' => is_object($leaveRequest) ? ($leaveRequest->id ?? null) : null,
                'recipient_id' => is_object($recipient) ? ($recipient->id ?? null) : null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('LeaveSmsService failed', [
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
