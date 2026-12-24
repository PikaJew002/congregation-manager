<?php

namespace Tests\Feature\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Models\EmailRecipient;
use App\Support\Logos\FinishedLogo;
use App\Support\Logos\LogoFinisher;
use App\Support\Logos\UnusableLogo;
use GdImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('files');
    }

    public function test_an_owner_uploads_replaces_and_removes_the_logo(): void
    {
        [$team, $owner] = $this->owner();

        $this->actingAs($owner)->post(route('teams.logo.update', $team->slug), ['logo' => $this->upload()])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('teams.edit', $team->slug));

        $first = $team->fresh()->logo;
        Storage::disk('files')->assertExists("logos/{$first['name']}.png");

        $this->actingAs($owner)->get(route('teams.edit', $team->slug))
            ->assertInertia(fn (Assert $page) => $page->where('team.logo.backdrop', '#ffffff')->has('team.logo.url'));

        $this->actingAs($owner)->post(route('teams.logo.update', $team->slug), ['logo' => $this->upload()]);
        $second = $team->fresh()->logo;
        $this->assertNotSame($first['name'], $second['name']);
        Storage::disk('files')->assertMissing("logos/{$first['name']}.png");

        $this->actingAs($owner)->delete(route('teams.logo.destroy', $team->slug))->assertSessionHasNoErrors();
        $this->assertNull($team->fresh()->logo);
        Storage::disk('files')->assertMissing("logos/{$second['name']}.png");
    }

    public function test_members_cannot_change_the_logo(): void
    {
        [$team] = $this->owner();
        $member = User::factory()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value]);

        $this->actingAs($member)->post(route('teams.logo.update', $team->slug), ['logo' => $this->upload()])->assertForbidden();
        $this->actingAs($member)->delete(route('teams.logo.destroy', $team->slug))->assertForbidden();
        $this->assertNull($team->fresh()->logo);
    }

    public function test_svgs_and_files_that_are_not_images_are_refused(): void
    {
        [$team, $owner] = $this->owner();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><script>alert(1)</script></svg>';

        foreach (['logo.svg' => $svg, 'logo.png' => $svg, 'fake.png' => 'not an image'] as $name => $contents) {
            $this->actingAs($owner)
                ->post(route('teams.logo.update', $team->slug), ['logo' => UploadedFile::fake()->createWithContent($name, $contents)])
                ->assertSessionHasErrors('logo');
        }

        $this->assertNull($team->fresh()->logo);
    }

    public function test_anyone_can_see_a_logo_and_browsers_may_keep_it(): void
    {
        $team = $this->teamWithLogo();

        $response = $this->get(route('logos.show', $team->logo['name']))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies());
        $this->get('/logos/'.str_repeat('a', 40).'.png')->assertNotFound();
    }

    public function test_public_pages_show_the_congregations_logo(): void
    {
        $team = $this->teamWithLogo();
        $url = route('logos.show', $team->logo['name'], false);

        $recipient = EmailRecipient::query()->create(['team_id' => $team->id, 'email' => 'reader@example.com', 'status' => 'subscribed']);
        $this->get($recipient->unsubscribeUrl())
            ->assertInertia(fn (Assert $page) => $page->where('congregation.name', $team->name)->where('congregation.logo.url', $url));

        $invitation = $team->invitations()->create([
            'email' => 'new@example.com',
            'role' => TeamRole::Member,
            'invited_by' => $team->owner()->getKey(),
            'expires_at' => now()->addDay(),
        ]);

        foreach ([route('invitations.show', $invitation), route('login', ['invitation' => $invitation->code]), route('register', ['invitation' => $invitation->code])] as $page) {
            $this->get($page)->assertInertia(fn (Assert $page) => $page->where('congregation.logo.url', $url));
        }

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('congregation', null));
    }

    public function test_a_dark_logo_goes_on_white_with_its_margins_trimmed(): void
    {
        $image = $this->clear(600, 600);
        $this->box($image, [20, 40, 120], 200, 250, 399, 349);

        $logo = $this->finish($image);

        $this->assertSame('#ffffff', $logo->backdrop);
        $this->assertSame([220, 120], [$logo->width, $logo->height]);
    }

    public function test_a_white_logo_goes_on_a_dark_backdrop(): void
    {
        $image = $this->clear(300, 200);
        $this->box($image, [255, 255, 255], 20, 20, 279, 179);

        $logo = $this->finish($image);
        $finished = imagecreatefromstring($logo->png);

        $this->assertSame('#18181b', $logo->backdrop);
        $this->assertSame(0x18181B, imagecolorat($finished, 0, 0));
        $this->assertSame(0xFFFFFF, imagecolorat($finished, intdiv($logo->width, 2), intdiv($logo->height, 2)));
    }

    public function test_a_logo_with_black_and_white_parts_goes_on_gray(): void
    {
        $image = $this->clear(400, 200);
        $this->box($image, [0, 0, 0], 0, 0, 190, 199);
        $this->box($image, [255, 255, 255], 210, 0, 399, 199);

        $this->assertSame('#71717a', $this->finish($image)->backdrop);
    }

    public function test_white_inside_a_darker_shape_stays_on_white(): void
    {
        // Two shapes with a gap, so not a badge.
        $image = $this->clear(400, 200);

        foreach ([10, 210] as $left) {
            $this->box($image, [0, 60, 160], $left, 10, $left + 169, 189);
            $this->box($image, [255, 255, 255], $left + 20, 30, $left + 149, 169);
        }

        $this->assertSame('#ffffff', $this->finish($image)->backdrop);
    }

    public function test_a_badge_with_its_own_background_stays_see_through_around_its_shape(): void
    {
        // A cream disc with blue lettering, like a round emblem. Cream alone
        // would be too pale for white.
        $image = $this->clear(400, 400);
        imagefilledellipse($image, 200, 200, 360, 360, imagecolorallocate($image, 247, 243, 234));
        $this->box($image, [46, 49, 145], 120, 170, 280, 230);

        $logo = $this->finish($image);
        $finished = imagecreatefromstring($logo->png);

        $this->assertNull($logo->backdrop);
        $this->assertSame(127, imagecolorat($finished, 0, 0) >> 24);
        $this->assertSame(0x2E3191, imagecolorat($finished, intdiv($logo->width, 2), intdiv($logo->height, 2)));
    }

    public function test_a_plain_pale_disc_still_gets_a_backdrop(): void
    {
        $image = $this->clear(400, 400);
        imagefilledellipse($image, 200, 200, 360, 360, imagecolorallocate($image, 247, 243, 234));

        $this->assertSame('#18181b', $this->finish($image)->backdrop);
    }

    public function test_a_logo_on_a_solid_color_keeps_that_color(): void
    {
        $image = $this->clear(500, 300);
        $this->box($image, [128, 0, 32], 0, 0, 499, 299);
        $this->box($image, [255, 255, 255], 200, 100, 319, 199);

        $logo = $this->finish($image);

        $this->assertSame('#800020', $logo->backdrop);
        $this->assertSame([170, 150], [$logo->width, $logo->height]);
    }

    public function test_a_photo_is_kept_whole(): void
    {
        $image = imagecreatetruecolor(400, 200);

        for ($x = 0; $x < 400; $x++) {
            imageline($image, $x, 0, $x, 199, imagecolorallocate($image, intdiv($x * 255, 400), 100, 255 - intdiv($x * 255, 400)));
        }

        $logo = $this->finish($image);
        $this->assertSame([400, 200], [$logo->width, $logo->height]);
    }

    public function test_a_sideways_phone_photo_is_turned_upright(): void
    {
        // Red on the left and blue on the right, marked "turn 90° clockwise":
        // upright, red is on top.
        $image = imagecreatetruecolor(400, 200);
        $this->box($image, [255, 0, 0], 0, 0, 199, 199);
        $this->box($image, [0, 0, 255], 200, 0, 399, 199);
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $jpeg = "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $logo = (new LogoFinisher)->finish($jpeg);
        $finished = imagecreatefromstring($logo->png);

        $this->assertGreaterThan($logo->width, $logo->height);
        $top = imagecolorat($finished, intdiv($logo->width, 2), 20);
        $this->assertGreaterThan(200, ($top >> 16) & 0xFF);
        $this->assertLessThan(50, $top & 0xFF);
    }

    public function test_blank_and_tiny_images_are_refused_with_a_reason(): void
    {
        $tiny = $this->clear(500, 500);
        $this->box($tiny, [0, 0, 0], 10, 10, 40, 40);
        $solid = $this->clear(300, 300);
        $this->box($solid, [255, 255, 255], 0, 0, 299, 299);

        foreach ([[$tiny, 'too small'], [$this->clear(300, 300), 'blank'], [$solid, 'blank']] as [$image, $reason]) {
            try {
                $this->finish($image);
                $this->fail("Expected: {$reason}");
            } catch (UnusableLogo $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }
    }

    public function test_a_huge_logo_is_scaled_down(): void
    {
        $image = $this->clear(3000, 500);
        $this->box($image, [0, 0, 0], 10, 10, 2989, 489);

        $logo = $this->finish($image);

        $this->assertLessThanOrEqual(1000, $logo->width);
        $this->assertEqualsWithDelta(6, $logo->width / $logo->height, 1.1);
    }

    /**
     * @return array{Team, User}
     */
    private function owner(): array
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        return [$team, $owner];
    }

    private function teamWithLogo(): Team
    {
        [$team, $owner] = $this->owner();
        $this->actingAs($owner)->post(route('teams.logo.update', $team->slug), ['logo' => $this->upload()])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $team->fresh();
    }

    private function upload(): UploadedFile
    {
        $image = $this->clear(300, 200);
        $this->box($image, [20, 40, 120], 20, 20, 279, 179);

        return UploadedFile::fake()->createWithContent('logo.png', $this->png($image));
    }

    private function clear(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));

        return $image;
    }

    /**
     * @param  array{int, int, int}  $rgb
     */
    private function box(GdImage $image, array $rgb, int $left, int $top, int $right, int $bottom): void
    {
        imagefilledrectangle($image, $left, $top, $right, $bottom, imagecolorallocate($image, ...$rgb));
    }

    private function png(GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function finish(GdImage $image): FinishedLogo
    {
        return (new LogoFinisher)->finish($this->png($image));
    }
}
