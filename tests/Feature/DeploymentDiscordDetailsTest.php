<?php

use App\Jobs\SendMessageToDiscordJob;
use App\Livewire\Notifications\Discord as NotificationDiscord;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Application\DeploymentFailed;
use App\Notifications\Application\DeploymentSuccess;
use App\Notifications\Channels\DiscordChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const DEPLOYMENT_DISCORD_COMMIT_SHA = '3f9c2a7b1d4e5f60718293a4b5c6d7e8f9012345';

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);

    $this->team = Team::factory()->create();
    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $destination = StandaloneDocker::factory()->create([
        'server_id' => $server->id,
        'network' => 'discord-details-'.fake()->unique()->word(),
    ]);
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);

    $this->application = Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => StandaloneDocker::class,
        'git_repository' => 'https://github.com/acme/shop.git',
        'git_branch' => 'main',
        'fqdn' => 'https://shop.example.com',
    ]);
});

function discordDeploymentRow(Application $application, array $attributes = []): ApplicationDeploymentQueue
{
    return ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'deploy-'.fake()->unique()->uuid(),
        'commit' => DEPLOYMENT_DISCORD_COMMIT_SHA,
        'commit_message' => "Add checkout page\n\nHandles card and wallet payments.",
        'status' => 'finished',
        ...$attributes,
    ]);
}

function discordPreview(Application $application, ?string $title = 'Add checkout page'): ApplicationPreview
{
    return ApplicationPreview::forceCreate([
        'application_id' => $application->id,
        'pull_request_id' => 42,
        'pull_request_html_url' => 'https://github.com/acme/shop/pull/42',
        'pull_request_title' => $title,
    ]);
}

function enableDiscordDeploymentDetails(Team $team, bool $pullRequest = false, bool $commit = false): void
{
    $team->discordNotificationSettings->update([
        'deployment_pull_request_details_discord_notifications' => $pullRequest,
        'deployment_commit_details_discord_notifications' => $commit,
    ]);
    $team->refresh();
}

/** @return array{description: string, fields: array<string, string>} */
function renderDeploymentDiscord(string $notificationClass, Application $application, Team $team, ?ApplicationPreview $preview = null): array
{
    $deployment = discordDeploymentRow($application, ['pull_request_id' => $preview?->pull_request_id ?? 0]);
    $embed = (new $notificationClass($application, $deployment->deployment_uuid, $preview, $deployment))->toDiscord($team)->toPayload()['embeds'][0];

    return ['description' => $embed['description'], 'fields' => collect($embed['fields'])->pluck('value', 'name')->all()];
}

it('leaves preview deployment messages unchanged when both settings are off', function (string $notificationClass) {
    $message = renderDeploymentDiscord($notificationClass, $this->application, $this->team, discordPreview($this->application));

    expect($message['description'])->toBe('Pull request: 42')
        ->and($message['fields'])->not->toHaveKeys(['Commit', 'Commit message']);
})->with([DeploymentSuccess::class, DeploymentFailed::class]);

it('links the pull request title when pull request details are on', function (string $notificationClass) {
    enableDiscordDeploymentDetails($this->team, pullRequest: true);

    $message = renderDeploymentDiscord($notificationClass, $this->application, $this->team, discordPreview($this->application));

    expect($message['description'])->toBe('Pull request: [#42 Add checkout page](https://github.com/acme/shop/pull/42)');
})->with([DeploymentSuccess::class, DeploymentFailed::class]);

it('links only the pull request number when the preview has no title', function () {
    enableDiscordDeploymentDetails($this->team, pullRequest: true);

    $message = renderDeploymentDiscord(DeploymentSuccess::class, $this->application, $this->team, discordPreview($this->application, null));

    expect($message['description'])->toBe('Pull request: [#42](https://github.com/acme/shop/pull/42)');
});

it('escapes markdown in the pull request title', function () {
    enableDiscordDeploymentDetails($this->team, pullRequest: true);
    $preview = discordPreview($this->application, 'Fix [login](https://evil.example) *now*');

    $message = renderDeploymentDiscord(DeploymentSuccess::class, $this->application, $this->team, $preview);

    expect($message['description'])
        ->toContain('Fix \[login\]\(https://evil.example\) \*now\*')
        ->not->toContain('[login](https://evil.example)');
});

it('adds the commit, branch, and commit subject when commit details are on', function (string $notificationClass) {
    enableDiscordDeploymentDetails($this->team, commit: true);

    $message = renderDeploymentDiscord($notificationClass, $this->application, $this->team);

    expect($message['fields'])->toMatchArray([
        'Commit' => '[`3f9c2a7`](https://github.com/acme/shop/commit/'.DEPLOYMENT_DISCORD_COMMIT_SHA.')',
        'Branch' => 'main',
        'Commit message' => 'Add checkout page',
    ]);
})->with([DeploymentSuccess::class, DeploymentFailed::class]);

it('uses the settings of the notified team when sending through the Discord channel', function () {
    Queue::fake();
    $this->team->discordNotificationSettings->update(['discord_enabled' => true, 'discord_webhook_url' => 'https://discord.com/api/webhooks/1/token']);
    enableDiscordDeploymentDetails($this->team, pullRequest: true);
    $preview = discordPreview($this->application);
    $deployment = discordDeploymentRow($this->application, ['pull_request_id' => 42]);

    (new DiscordChannel)->send($this->team, new DeploymentSuccess($this->application, $deployment->deployment_uuid, $preview, $deployment));

    Queue::assertPushed(SendMessageToDiscordJob::class, fn (SendMessageToDiscordJob $job): bool => $job->message->description === 'Pull request: [#42 Add checkout page](https://github.com/acme/shop/pull/42)');
});

it('lets team admins turn on the deployment details from Discord notification settings', function () {
    $admin = User::factory()->create();
    $this->team->members()->attach($admin->id, ['role' => 'admin']);
    $this->actingAs($admin);
    session(['currentTeam' => $this->team]);
    Cache::flush();

    Livewire::test(NotificationDiscord::class)
        ->set('deploymentPullRequestDetailsDiscordNotifications', true)
        ->set('deploymentCommitDetailsDiscordNotifications', true)
        ->call('instantSaveDeploymentDetails')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    $settings = $this->team->discordNotificationSettings->fresh();
    expect($settings->deployment_pull_request_details_discord_notifications)->toBeTrue()
        ->and($settings->deployment_commit_details_discord_notifications)->toBeTrue();
});

it('does not let team members change the deployment details settings', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);
    Cache::flush();

    Livewire::test(NotificationDiscord::class)
        ->set('deploymentPullRequestDetailsDiscordNotifications', true)
        ->set('deploymentCommitDetailsDiscordNotifications', true)
        ->call('instantSaveDeploymentDetails')
        ->assertSet('deploymentPullRequestDetailsDiscordNotifications', false)
        ->assertSet('deploymentCommitDetailsDiscordNotifications', false);

    $settings = $this->team->discordNotificationSettings->fresh();
    expect($settings->deployment_pull_request_details_discord_notifications)->toBeFalse()
        ->and($settings->deployment_commit_details_discord_notifications)->toBeFalse();
});
