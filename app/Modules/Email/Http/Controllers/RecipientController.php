<?php

namespace App\Modules\Email\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\Email\Models\EmailList;
use App\Modules\Email\Models\EmailRecipient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Contacts: every address the congregation emails, once each, and the lists
 * they are on. A contact's status says whether they get any mail at all;
 * each email goes to the lists and contacts chosen for it.
 */
class RecipientController extends Controller
{
    public function index(Team $current_team): Response
    {
        return Inertia::render('email/Recipients', [
            'recipients' => EmailRecipient::query()->forTeam($current_team)
                ->with(['lists' => fn ($query) => $query->select('email_lists.id')])
                ->orderBy('email')
                ->get()
                ->map(fn (EmailRecipient $recipient) => [
                    ...$recipient->only(['id', 'email', 'name', 'status', 'status_reason', 'unsubscribed_at', 'created_at']),
                    'lists' => $recipient->lists->map(fn (EmailList $list) => [
                        'id' => $list->id,
                        'left_at' => $list->getRelation('pivot')->getAttribute('unsubscribed_at'),
                    ])->values(),
                ]),
            'lists' => EmailList::query()->forTeam($current_team)
                ->withCount(['members', 'emails'])
                ->orderBy('name')
                ->get(['id', 'name', 'description']),
        ]);
    }

    public function store(Request $request, Team $current_team): RedirectResponse
    {
        $data = $request->validate([
            'entries' => ['required', 'string'],
            'list_id' => ['nullable', 'integer', Rule::exists('email_lists', 'id')->where('team_id', $current_team->id)],
        ]);
        $list = isset($data['list_id']) ? EmailList::query()->forTeam($current_team)->whereKey($data['list_id'])->first() : null;

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $data['entries'])) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            [$email, $name] = array_pad(array_map('trim', explode(',', $line, 2)), 2, null);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $recipient = EmailRecipient::query()->firstOrNew(['team_id' => $current_team->id, 'email' => Str::lower($email)]);
            $recipient->name = $name ?: $recipient->name;

            // Someone who reported the email as spam has to sign up again
            // themselves; adding them back in bulk does not resubscribe them.
            if ($recipient->status !== 'complained') {
                $recipient->fill(['status' => 'subscribed', 'status_reason' => null, 'soft_bounce_count' => 0, 'unsubscribed_at' => null]);
            }

            $recipient->save();

            // Adding someone to a list again puts them back on it, even if
            // they had left it.
            $list?->recipients()->syncWithoutDetaching([$recipient->id => ['unsubscribed_at' => null]]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $list ? __('Contacts saved and added to :list.', ['list' => $list->name]) : __('Contacts saved.')]);

        return back();
    }

    /**
     * Change a contact's name, their status, or both. A name on its own leaves
     * the status alone, so naming someone who unsubscribed or bounced does not
     * touch when or why.
     */
    public function update(Request $request, Team $current_team, EmailRecipient $recipient): RedirectResponse
    {
        abort_unless($recipient->team_id === $current_team->id, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'required', Rule::in(['subscribed', 'unsubscribed'])],
        ]);

        $status = $data['status'] ?? null;

        if ($recipient->status === 'complained' && $status === 'subscribed') {
            throw ValidationException::withMessages(['status' => __('This person reported an email as spam. If they ask to get it again, remove them and add them again.')]);
        }

        if (array_key_exists('name', $data)) {
            $recipient->name = $data['name'];
        }

        if ($status !== null) {
            $recipient->fill([
                'status' => $status,
                'status_reason' => null,
                'soft_bounce_count' => 0,
                'unsubscribed_at' => $status === 'unsubscribed' ? now() : null,
            ]);
        }

        $recipient->save();

        return back();
    }

    public function destroy(Team $current_team, EmailRecipient $recipient): RedirectResponse
    {
        abort_unless($recipient->team_id === $current_team->id, 404);
        $recipient->delete();

        return back();
    }
}
