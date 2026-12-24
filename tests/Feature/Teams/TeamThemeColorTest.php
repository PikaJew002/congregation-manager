<?php

namespace Tests\Feature\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Models\EmailRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamThemeColorTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_sets_and_removes_the_color_and_public_pages_get_it(): void
    {
        [$team, $owner] = $this->teamWith(TeamRole::Owner);
        $recipient = EmailRecipient::query()->create(['team_id' => $team->id, 'email' => 'reader@example.com', 'status' => 'subscribed']);

        $this->actingAs($owner)
            ->patch(route('teams.theme-color.update', $team->slug), ['theme_color' => ' 173B63 '])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('teams.edit', $team->slug));
        $this->assertSame('#173b63', $team->fresh()->theme_color);

        $this->get(route('teams.edit', $team->slug))->assertInertia(fn (Assert $page) => $page->where('team.themeColor', '#173b63'));
        $this->get($recipient->unsubscribeUrl())->assertInertia(fn (Assert $page) => $page->where('congregation.themeColor', '#173b63'));

        $this->patch(route('teams.theme-color.update', $team->slug), ['theme_color' => ''])->assertSessionHasNoErrors();
        $this->assertNull($team->fresh()->theme_color);
    }

    public function test_only_color_codes_are_accepted(): void
    {
        [$team, $owner] = $this->teamWith(TeamRole::Owner);

        foreach (['blue', '#12345', '#fff', 'red;background:url(x)', "#173b63\n;"] as $value) {
            $this->actingAs($owner)
                ->patch(route('teams.theme-color.update', $team->slug), ['theme_color' => $value])
                ->assertSessionHasErrors('theme_color');
        }

        $this->patch(route('teams.theme-color.update', $team->slug))->assertSessionHasErrors('theme_color');
        $this->assertNull($team->fresh()->theme_color);
    }

    public function test_members_cannot_change_the_color(): void
    {
        [$team, $member] = $this->teamWith(TeamRole::Member);

        $this->actingAs($member)
            ->patch(route('teams.theme-color.update', $team->slug), ['theme_color' => '#173b63'])
            ->assertForbidden();
    }

    /**
     * @return array{Team, User}
     */
    private function teamWith(TeamRole $role): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => $role->value]);

        return [$team, $user];
    }
}
