<?php

namespace App\Support;

use App\Actions\Articles\ManageArticles;
use App\Actions\TanyaHukum\ManageLegalQuestions;
use App\Models\LegalAnswer;
use App\Models\LegalQuestion;
use App\Models\User;
use App\Support\Cms\CmsClient;

/**
 * How far a Tanya Hukum question is (after-deploy v2 D68–D71): its stage, what it waits for and what one
 * person can do now. Shown in the discussion room, on the question page and in the app API.
 *
 * Stages: discussion (no answer yet) → answer (a draft) → approval → sending (approved, not accepted by the
 * website yet) → sent. A correction goes through them again.
 *
 * @phpstan-type Can array{draft: bool, submit: bool, approve: bool, reopen: bool, correct: bool, resend: bool}
 */
final class TanyaHukumProgress
{
    /**
     * @param  Can  $can
     */
    private function __construct(
        public readonly string $stage,
        public readonly ?LegalAnswer $open,
        public readonly ?LegalAnswer $sent,
        public readonly array $can,
        public readonly string $waitsFor,
        public readonly bool $problem,
    ) {}

    public static function of(LegalQuestion $question, User $user): self
    {
        $open = app(ManageLegalQuestions::class)->open($question)?->load(['drafter', 'approvals.approver']);
        $sent = $question->answers()->where('status', 'sent')->orderByDesc('version')->first();

        $stage = match (true) {
            $open?->status === 'draft' => 'answer',
            $open?->status === 'awaiting' => 'approval',
            $open !== null => 'sending',
            $sent !== null => 'sent',
            default => 'discussion',
        };

        $writer = self::mayWrite($user);

        return new self(
            stage: $stage,
            open: $open,
            sent: $sent,
            can: [
                'draft' => $writer && in_array($stage, ['discussion', 'answer'], true),
                'submit' => $writer && $stage === 'answer',
                'approve' => $stage === 'approval' && self::mayApprove($user)
                    && $open->drafted_by !== $user->id && ! $open->approvals->contains('approver_id', $user->id),
                'reopen' => $writer && $stage === 'approval',
                'correct' => $writer && $stage === 'sent',
                'resend' => $writer && $stage === 'sending' && CmsClient::enabled(),
            ],
            waitsFor: self::describe($stage, $open, $sent),
            problem: $stage === 'sending' && ($open->error !== null || ! CmsClient::enabled()),
        );
    }

    /**
     * Who writes the final answer (D68): every active muhadhir, Admin, Superadmin and the academic monitor.
     */
    public static function mayWrite(User $user): bool
    {
        return $user->is_active && (DiscussionAccess::oversees($user) || ManageArticles::isMuhadhir($user));
    }

    /**
     * Who approves it (D69): active muhadhir only.
     */
    public static function mayApprove(User $user): bool
    {
        return $user->is_active && ManageArticles::isMuhadhir($user);
    }

    /**
     * The next thing this person can do, as the label of the main button; null when it is not their turn.
     */
    public function action(): ?string
    {
        if ($this->can['approve']) {
            return __('Read and approve');
        }

        if ($this->can['resend'] && $this->problem) {
            return __('Send again');
        }

        if ($this->can['draft']) {
            return $this->stage === 'answer' ? __('Continue the draft') : __('Write the final answer');
        }

        return null;
    }

    private static function describe(string $stage, ?LegalAnswer $open, ?LegalAnswer $sent): string
    {
        return match ($stage) {
            'answer' => __(':name is writing the final answer (last saved :time).', [
                'name' => (string) $open?->drafter->name,
                'time' => (string) $open?->updated_at->diffForHumans(),
            ]),
            'approval' => __(':count of :needed approvals. It waits for a muhadhir other than the writer (:name).', [
                'count' => (int) $open?->approvals->count(),
                'needed' => ManageLegalQuestions::APPROVALS_NEEDED,
                'name' => (string) $open?->drafter->name,
            ]),
            'sending' => match (true) {
                ! CmsClient::enabled() => __('Approved, but not sent: the connection to the website is not set up. A Superadmin sets it up; the answer is then sent by itself within a day, or at once with "Send again".'),
                $open?->error !== null => (string) $open->error,
                default => __('Approved. It is sent to the website within a few minutes.'),
            },
            'sent' => match (true) {
                (bool) $sent?->correction_pending => __('The correction was sent. The website moderator decides whether to apply it.'),
                $sent?->cms_status === 'published' => __('The answer is on the website.'),
                default => __('The answer was sent. The website admin publishes it.'),
            },
            default => __('No final answer yet. After the discussion a muhadhir, Admin or the academic monitor writes it.'),
        };
    }
}
