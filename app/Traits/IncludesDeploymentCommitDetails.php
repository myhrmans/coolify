<?php

namespace App\Traits;

use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Notifications\Dto\DiscordMessage;
use App\Notifications\ImageScan\NotificationText;
use Illuminate\Support\Str;

trait IncludesDeploymentCommitDetails
{
    public ?string $commit_sha = null;

    public ?string $commit_message = null;

    public ?string $commit_url = null;

    public ?string $commit_branch = null;

    /** Store plain strings from the job's in-memory deployment, so no query runs here. */
    protected function resolveDeploymentCommitDetails(Application $application, ?ApplicationDeploymentQueue $deployment, ?ApplicationPreview $preview = null): void
    {
        if (! $deployment) {
            return;
        }

        $commit = trim((string) $deployment->commit);
        if (preg_match('/^[0-9a-f]{7,64}$/i', $commit) === 1) {
            $this->commit_sha = $commit;
            $this->commit_url = $application->gitCommitLink($commit);
        }

        $message = trim(mb_scrub((string) $deployment->commitMessage(), 'UTF-8'));
        if ($message !== '') {
            $this->commit_message = Str::limit($message, 1000);
        }

        if (is_null($preview) && filled($application->git_branch)) {
            $this->commit_branch = $application->git_branch;
        }
    }

    /** @return array{sha: string|null, short_sha: string|null, url: string|null, branch: string|null, message: string|null}|null */
    protected function deploymentCommitDetailsForMail(?object $notifiable): ?array
    {
        $enabled = (bool) data_get($notifiable, 'emailNotificationSettings.deployment_commit_details_email_notifications', false);

        if (! $enabled || (is_null($this->commit_sha) && is_null($this->commit_message))) {
            return null;
        }

        return [
            'sha' => $this->commit_sha,
            'short_sha' => $this->commit_sha ? substr($this->commit_sha, 0, 7) : null,
            'url' => $this->commit_url,
            'branch' => $this->commit_branch ? self::escapeMailMarkdown($this->commit_branch) : null,
            'message' => $this->commit_message ? self::formatCommitMessageForMail($this->commit_message) : null,
        ];
    }

    protected function discordPullRequestDescription(ApplicationPreview $preview, ?object $notifiable): string
    {
        if (! data_get($notifiable, 'discordNotificationSettings.deployment_pull_request_details_discord_notifications', false)) {
            return 'Pull request: '.$preview->pull_request_id;
        }

        $text = trim('#'.$preview->pull_request_id.' '.NotificationText::discord(NotificationText::limit($preview->pull_request_title, 200)));

        return 'Pull request: '.(filled($preview->pull_request_html_url) ? "[{$text}]({$preview->pull_request_html_url})" : $text);
    }

    protected function addDeploymentCommitDetailsToDiscord(DiscordMessage $message, ?object $notifiable): void
    {
        if (! data_get($notifiable, 'discordNotificationSettings.deployment_commit_details_discord_notifications', false)) {
            return;
        }

        if ($this->commit_sha) {
            $shortSha = '`'.substr($this->commit_sha, 0, 7).'`';
            $message->addField('Commit', $this->commit_url ? "[{$shortSha}]({$this->commit_url})" : $shortSha, true);
        }
        if ($this->commit_branch) {
            $message->addField('Branch', NotificationText::discord($this->commit_branch), true);
        }
        if ($this->commit_message) {
            $message->addField('Commit message', NotificationText::discord(NotificationText::limit(Str::before($this->commit_message, "\n"), 200)));
        }
    }

    /** Escape Markdown in user-controlled text; Blade escapes the HTML. */
    private static function escapeMailMarkdown(string $text): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~=])/u', '\\\\$1', $text);
    }

    private static function formatCommitMessageForMail(string $message): string
    {
        $paragraphs = preg_split('/\R\s*\R/u', str_replace("\r\n", "\n", $message));

        return collect($paragraphs)
            ->map(fn (string $paragraph): string => collect(preg_split('/\R/u', $paragraph))
                ->map(fn (string $line): string => self::escapeMailMarkdown(trim($line)))
                ->filter(fn (string $line): bool => $line !== '')
                ->implode("\\\n"))
            ->filter(fn (string $paragraph): bool => $paragraph !== '')
            ->implode("\n\n");
    }
}
