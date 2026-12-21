<?php

namespace App\Modules\Email\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\Email\Models\EmailList;
use App\Modules\Email\Models\EmailRecipient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The congregation's email lists, and who is on each. Lists are managed on
 * the Contacts page.
 */
class EmailListController extends Controller
{
    public function store(Request $request, Team $current_team): RedirectResponse
    {
        EmailList::query()->create(['team_id' => $current_team->id, ...$this->validated($request, $current_team)]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('List created.')]);

        return back();
    }

    public function update(Request $request, Team $current_team, EmailList $list): RedirectResponse
    {
        abort_unless($list->team_id === $current_team->id, 404);

        $list->update($this->validated($request, $current_team, $list));

        return back();
    }

    /** The contacts stay; emails that went to it go to their other lists and people. */
    public function destroy(Team $current_team, EmailList $list): RedirectResponse
    {
        abort_unless($list->team_id === $current_team->id, 404);

        $list->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('List deleted. Its contacts are still in Contacts.')]);

        return back();
    }

    /** Put a contact on a list, or back on one they left. */
    public function addMember(Team $current_team, EmailList $list, EmailRecipient $recipient): RedirectResponse
    {
        abort_unless($list->team_id === $current_team->id && $recipient->team_id === $current_team->id, 404);

        $list->recipients()->syncWithoutDetaching([$recipient->id => ['unsubscribed_at' => null]]);

        return back();
    }

    public function removeMember(Team $current_team, EmailList $list, EmailRecipient $recipient): RedirectResponse
    {
        abort_unless($list->team_id === $current_team->id && $recipient->team_id === $current_team->id, 404);

        $list->recipients()->detach($recipient->id);

        return back();
    }

    /**
     * @return array{name: string, description: string|null}
     */
    private function validated(Request $request, Team $team, ?EmailList $list = null): array
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('email_lists', 'name')->where('team_id', $team->id)->ignore($list?->id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
        ], [
            'name.unique' => __('There is already a list with that name.'),
        ]);

        return ['name' => $data['name'], 'description' => $data['description'] ?? null];
    }
}
