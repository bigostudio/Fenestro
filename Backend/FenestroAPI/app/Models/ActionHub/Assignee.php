<?php

namespace App\Models\ActionHub;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A person who can be assigned to Action Hub actions, with the contact number that the Snag / Service
 * "Service Scheduled" and "Rescheduled" WhatsApp messages give the customer (admin-managed:
 * Action Hub → Team contacts). Actions reference the person by name (action_hub_actions.assigned_to).
 *
 * Soft deletes (2026-11-18): Delete moves the person to "Team contact history" (deleted_at set); they are no
 * longer offered for new assignments, but every action assigned to them keeps that assignment and its history.
 * Restore brings back the same record — name and number unchanged. Records are never erased from the UI.
 */
class Assignee extends Model
{
    use SoftDeletes;

    protected $table = 'action_hub_assignees';

    protected $fillable = ['name', 'phone', 'sort_order', 'updated_by', 'deleted_by'];

    protected $casts = ['sort_order' => 'integer'];

    /** Active people in dropdown order (the seeded seven first, then people added later). */
    public static function ordered()
    {
        return static::query()->orderBy('sort_order')->orderBy('id');
    }

    /** "9876543210" → "+91 98765 43210" (as written in the customer's WhatsApp message); null without a number. */
    public function displayPhone(): ?string
    {
        $d = (string) $this->phone;

        return preg_match('/^[6-9]\d{9}$/', $d) ? '+91 '.substr($d, 0, 5).' '.substr($d, 5) : null;
    }
}
