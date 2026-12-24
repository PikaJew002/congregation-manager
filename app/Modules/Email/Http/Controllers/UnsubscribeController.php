<?php

namespace App\Modules\Email\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Email\Models\EmailList;
use App\Modules\Email\Models\EmailRecipient;
use App\Modules\Email\Models\EmailRun;
use App\Support\Logos\CongregationLogo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The link at the bottom of each email. When the link names the send it came
 * from, the person can leave the lists that send went to, or stop all mail
 * from the congregation; without one, or when they got it as an individual,
 * only stop all mail.
 */
class UnsubscribeController extends Controller
{
    public function show(string $token, ?string $run = null): Response
    {
        $recipient = $this->recipient($token);
        $emailRun = $this->run($recipient, $run);

        return Inertia::render('email/Unsubscribe', [
            'congregation' => CongregationLogo::congregation($recipient->team),
            'token' => $token,
            'run' => $emailRun?->id,
            'email' => $recipient->email,
            'unsubscribed' => $recipient->status !== 'subscribed',
            // The send's lists they are still on, and those they have left.
            'lists' => $emailRun ? $this->names($emailRun->listsFor($recipient)) : [],
            'left' => $emailRun ? $this->names($recipient->lists()
                ->whereIn('email_lists.id', $emailRun->list_ids ?? [])
                ->wherePivotNotNull('unsubscribed_at')
                ->orderBy('name')
                ->get()) : [],
        ]);
    }

    /**
     * Also what mail apps send for one-click unsubscribe (RFC 8058): a POST
     * with List-Unsubscribe=One-Click and no scope, which leaves the send's
     * lists when there are any and stops all mail otherwise.
     */
    public function store(Request $request, string $token, ?string $run = null): RedirectResponse
    {
        $recipient = $this->recipient($token);
        $emailRun = $this->run($recipient, $run);
        $lists = $emailRun ? $emailRun->listsFor($recipient) : new Collection;

        $data = $request->validate([
            'scope' => ['nullable', Rule::in(['lists', 'all'])],
        ]);
        $scope = $data['scope'] ?? ($lists->isNotEmpty() ? 'lists' : 'all');

        if ($scope === 'lists' && $lists->isNotEmpty()) {
            $recipient->lists()->updateExistingPivot($lists->modelKeys(), ['unsubscribed_at' => now()]);

            return back();
        }

        // Someone who complained is already off every list; keep that record.
        if ($recipient->status !== 'complained') {
            $recipient->update([
                'status' => 'unsubscribed',
                'unsubscribed_at' => now(),
            ]);
        }

        return back();
    }

    /**
     * @param  iterable<EmailList>  $lists
     * @return list<string>
     */
    private function names(iterable $lists): array
    {
        return array_values(collect($lists)->map(fn (EmailList $list) => $list->name)->all());
    }

    private function recipient(string $token): EmailRecipient
    {
        return EmailRecipient::query()->where('unsubscribe_token', $token)->firstOrFail();
    }

    /** The send the link came from, if it names one of this person's congregation's. */
    private function run(EmailRecipient $recipient, ?string $run): ?EmailRun
    {
        if ($run === null || ! ctype_digit($run)) {
            return null;
        }

        return EmailRun::query()->forTeam($recipient->team_id)->find((int) $run);
    }
}
