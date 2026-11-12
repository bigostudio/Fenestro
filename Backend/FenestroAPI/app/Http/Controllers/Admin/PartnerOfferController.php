<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PartnerOffer;
use App\Models\PartnerOfferAssignment;
use App\Models\User;
use App\Support\PartnerAccount;
use App\Support\PartnerCommission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → Partners: the offer catalogue and the offers given to individual partners. Admin-only (routes/api.php).
 * Offers are deactivated, never deleted; partner assignments are superseded, never overwritten.
 */
class PartnerOfferController extends Controller
{
    private const NO_HTML = 'not_regex:/[<>]/';

    public function index(): JsonResponse
    {
        $offers = PartnerOffer::withCount(['assignments as active_assignments' => fn ($q) => $q->where('status', PartnerOfferAssignment::ACTIVE)])
            ->orderByDesc('is_active')->orderBy('name')->get();

        return response()->json(['data' => $offers->map(fn (PartnerOffer $o) => $this->present($o))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(null));
        $offer = PartnerOffer::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return response()->json(['message' => "Offer \"{$offer->name}\" created.", 'data' => $this->present($offer->loadCount('assignments as active_assignments'))], 201);
    }

    public function update(Request $request, PartnerOffer $offer): JsonResponse
    {
        $data = $request->validate($this->rules($offer));
        $offer->fill($data + ['updated_by' => $request->user()->id])->save();

        // Partners who already hold this offer keep the terms they were given (assignments are snapshots).
        return response()->json(['message' => "Offer \"{$offer->name}\" saved. Partners who already hold it keep their assigned terms.", 'data' => $this->present($offer->loadCount(['assignments as active_assignments' => fn ($q) => $q->where('status', PartnerOfferAssignment::ACTIVE)]))]);
    }

    /** Current offer of every partner (for the Partners list). */
    public function assignments(): JsonResponse
    {
        $rows = PartnerOfferAssignment::where('status', PartnerOfferAssignment::ACTIVE)->with('assignedBy:id,name')->get();

        return response()->json(['data' => $rows->mapWithKeys(fn ($a) => [$a->partner_id => PartnerCommission::presentAssignment($a, true)])]);
    }

    /** One partner's current offer and full assignment history. */
    public function partnerOffers(User $user): JsonResponse
    {
        $this->assertPartner($user);
        $history = PartnerOfferAssignment::where('partner_id', $user->id)->with('assignedBy:id,name')->orderByDesc('id')->get();

        return response()->json([
            'partner' => ['id' => $user->id, 'name' => PartnerAccount::present($user)['name'], 'company' => PartnerAccount::present($user)['company']],
            'current' => PartnerCommission::presentAssignment($history->firstWhere('status', PartnerOfferAssignment::ACTIVE), true),
            'history' => $history->map(fn ($a) => PartnerCommission::presentAssignment($a, true))->values(),
        ]);
    }

    /** Give a partner an offer, customised for them. Supersedes the partner's previous offer (history kept). */
    public function assign(Request $request, User $user): JsonResponse
    {
        $this->assertPartner($user);
        if (! PartnerAccount::isApproved($user)) {
            return response()->json(['message' => 'Only approved partners can be given an offer.'], 422);
        }
        $data = $request->validate([
            'offer_id' => ['required', 'integer', Rule::exists('partner_offers', 'id')->where('is_active', true)],
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:100000', 'decimal:0,2'],
            'description' => ['nullable', 'string', 'max:2000', self::NO_HTML],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'promo_message' => ['nullable', 'string', 'max:500', self::NO_HTML],
            'eligibility' => ['nullable', 'string', 'max:2000', self::NO_HTML],
        ], ['offer_id.exists' => 'Choose an active offer from the catalogue.']);
        $offer = PartnerOffer::findOrFail($data['offer_id']);
        $assignment = PartnerCommission::assign($user, [
            'offer_id' => $offer->id,
            'offer_name' => $offer->name,
            'description' => $data['description'] ?? $offer->description,
            'commission_rate' => round((float) $data['commission_rate'], 2),
            'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null,
            'promo_message' => $data['promo_message'] ?? null,
            'eligibility' => $data['eligibility'] ?? $offer->eligibility,
        ], $request->user());

        $name = PartnerAccount::present($user)['name'];

        return response()->json([
            'message' => "{$offer->name} (₹".number_format((float) $assignment->commission_rate, 2)."/SFT) assigned to {$name}. New referrals use this rate; existing referrals keep theirs.",
            'data' => PartnerCommission::presentAssignment($assignment->load('assignedBy:id,name'), true),
        ], 201);
    }

    /** End the partner's current offer (new referrals get no default rate). */
    public function end(User $user): JsonResponse
    {
        $this->assertPartner($user);
        $ended = PartnerCommission::endCurrent($user);

        return response()->json(['message' => $ended ? 'The current offer was ended. Its history is kept.' : 'This partner has no current offer.', 'ended' => $ended]);
    }

    private function assertPartner(User $user): void
    {
        abort_unless($user->role === 'referral_partner' || PartnerAccount::isDualRole($user), 404);
    }

    private function rules(?PartnerOffer $offer): array
    {
        return [
            'name' => ['required', 'string', 'max:120', self::NO_HTML, Rule::unique('partner_offers', 'name')->ignore($offer?->id)],
            'description' => ['nullable', 'string', 'max:2000', self::NO_HTML],
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:100000', 'decimal:0,2'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'is_active' => ['required', 'boolean'],
            'promo_message' => ['nullable', 'string', 'max:500', self::NO_HTML],
            'eligibility' => ['nullable', 'string', 'max:2000', self::NO_HTML],
        ];
    }

    private function present(PartnerOffer $o): array
    {
        return [
            'id' => $o->id, 'name' => $o->name, 'description' => $o->description, 'commission_rate' => (float) $o->commission_rate,
            'starts_on' => $o->starts_on?->toDateString(), 'ends_on' => $o->ends_on?->toDateString(), 'is_active' => (bool) $o->is_active,
            'promo_message' => $o->promo_message, 'eligibility' => $o->eligibility,
            'active_assignments' => (int) ($o->active_assignments ?? 0), 'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }
}
