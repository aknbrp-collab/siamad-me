<?php

use App\Actions\Articles\ManageArticles;
use App\Enums\ArticleCategory;
use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleReview;
use App\Jobs\Cms\CheckArticle;
use App\Jobs\Cms\PushArticle;
use App\Support\Cms\CmsClient;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Article')] class extends Component {
    public Article $article;

    public string $reviewNote = '';

    /** The category a reviewer approves the article in (D61); starts as the author's choice. */
    public string $reviewCategory = '';

    public function mount(Article $article): void
    {
        abort_unless(ManageArticles::canView(auth()->user(), $article), 403);
        $this->article = $article;
        $this->reviewCategory = (string) $article->category?->value;
    }

    #[Computed]
    public function mine(): bool
    {
        return $this->article->user_id === auth()->id();
    }

    #[Computed]
    public function authorIsMuhadhir(): bool
    {
        return ManageArticles::isMuhadhir($this->article->author);
    }

    /**
     * Reviews, newest round first; shown to the author, muhadhir and staff.
     *
     * @return Collection<int, ArticleReview>
     */
    #[Computed]
    public function reviews(): Collection
    {
        return $this->article->reviews()->with('reviewer')->orderByDesc('round')->orderBy('id')->get();
    }

    #[Computed]
    public function canReview(): bool
    {
        return $this->article->status === ArticleStatus::InReview
            && ! $this->mine
            && ManageArticles::isMuhadhir(auth()->user())
            && ! $this->reviews->where('round', $this->article->review_round)->contains('reviewer_id', auth()->id());
    }

    #[Computed]
    public function canWithdraw(): bool
    {
        return $this->article->published_at !== null
            && $this->article->status !== ArticleStatus::Withdrawn
            && ($this->mine || auth()->user()->hasRole(Role::Admin, Role::Superadmin, Role::AcademicMonitor));
    }

    public function submit(ManageArticles $manage): void
    {
        $manage->submit($this->article, auth()->user());
        $this->refreshArticle(__('Sent for review. Two muhadhir approvals publish it.'));
    }

    public function publish(ManageArticles $manage): void
    {
        $manage->publish($this->article, auth()->user());
        $this->refreshArticle(__('Published. It is sent to the website editors.'));
    }

    public function review(bool $approve, ManageArticles $manage): void
    {
        $this->resetErrorBag();
        $manage->review($this->article, auth()->user(), $approve, $this->reviewNote, ArticleCategory::tryFrom($this->reviewCategory));
        $this->reviewNote = '';
        $this->refreshArticle($approve ? __('Approved.') : __('Sent back to the author with your note.'));
    }

    #[Computed]
    public function seesWebsite(): bool
    {
        return $this->article->published_at !== null
            && ($this->mine || auth()->user()->hasRole(Role::Admin, Role::Superadmin, Role::AcademicMonitor));
    }

    /**
     * Send the published version to the website again (e.g. after a refusal or an outage).
     */
    public function resend(): void
    {
        abort_unless($this->seesWebsite && CmsClient::enabled() && $this->article->status === ArticleStatus::Published, 403);

        // Articles from before categories (D62) get one before they go to the website again.
        if ($this->article->category === null) {
            $this->addError('article', __('Choose a category (Kajian Hadits, Kajian Umum or Mozaik) first: edit the article.'));

            return;
        }

        PushArticle::dispatch($this->article->id);
        Flux::toast(variant: 'success', text: __('Queued. The website status updates in a minute or two.'));
    }

    public function checkWebsite(): void
    {
        abort_unless($this->seesWebsite && CmsClient::enabled() && $this->article->cms_sent_at !== null, 403);
        CheckArticle::dispatch($this->article->id);
        Flux::toast(variant: 'success', text: __('Queued. The website status updates in a minute or two.'));
    }

    public function withdraw(ManageArticles $manage): void
    {
        $manage->withdraw($this->article, auth()->user());
        $this->refreshArticle(__('Withdrawn.'));
    }

    public function discard(ManageArticles $manage): void
    {
        $manage->discard($this->article, auth()->user());
        Flux::toast(variant: 'success', text: __('Draft deleted.'));
        $this->redirectRoute('articles.mine', navigate: true);
    }

    private function refreshArticle(string $message): void
    {
        $this->article->refresh();
        unset($this->reviews, $this->canReview, $this->canWithdraw);
        Flux::toast(variant: 'success', text: $message);
    }
}; ?>

<section class="w-full max-w-3xl">
    <div class="mb-6 flex flex-wrap items-start gap-3">
        <div class="me-auto min-w-0">
            <flux:heading size="xl" level="1">{{ $article->title }}</flux:heading>
            <flux:text class="mt-1">
                {{ $article->author->teacher?->displayName() ?? $article->author->name }}
                @if ($article->published_at) · {{ $article->published_at->translatedFormat('j F Y') }} @endif
                @if ($article->code) · <span class="font-mono text-xs">{{ $article->code }}</span> @endif
            </flux:text>
        </div>
        <div class="flex items-center gap-2">
            @if ($article->category)
                <flux:badge color="indigo" data-test="article-category">{{ $article->category->label() }}</flux:badge>
            @endif
            <flux:badge :color="$article->status->color()">{{ $article->status->label() }}</flux:badge>
        </div>
    </div>

    @if ($this->mine && $article->category === null && $article->status !== ArticleStatus::InReview)
        <flux:callout icon="tag" color="amber" class="mb-4" data-test="choose-category"
            :text="$article->published_at
                ? __('Choose a category before sending it again: edit the article. The published version stays online meanwhile.')
                : __('Choose a category before sending or publishing: edit the article.')" />
    @endif

    @error('article')
        <flux:callout variant="danger" icon="exclamation-triangle" class="mb-4" :text="$message" />
    @enderror

    @if ($this->mine || $this->canWithdraw)
        <div class="mb-6 flex flex-wrap gap-2">
            @if ($this->mine && $article->status !== ArticleStatus::InReview)
                <flux:button size="sm" icon="pencil-square" :href="route('articles.edit', $article)" wire:navigate>{{ __('Edit') }}</flux:button>
            @endif
            @if ($this->mine && ! $this->authorIsMuhadhir && in_array($article->status, [ArticleStatus::Draft, ArticleStatus::ChangesRequested], true))
                <flux:button size="sm" variant="primary" icon="paper-airplane" wire:click="submit" data-test="submit-article">{{ __('Send for review') }}</flux:button>
            @endif
            @if ($this->mine && $this->authorIsMuhadhir && $article->status !== ArticleStatus::Published && $article->status !== ArticleStatus::InReview)
                <flux:button size="sm" variant="primary" icon="globe-alt" wire:click="publish" data-test="publish-article">{{ $article->published_at ? __('Publish again') : __('Publish') }}</flux:button>
            @endif
            @if ($this->canWithdraw)
                <flux:button size="sm" variant="danger" icon="arrow-down-tray" wire:click="withdraw" wire:confirm="{{ __('Withdraw this article from the website?') }}" data-test="withdraw-article">{{ __('Withdraw') }}</flux:button>
            @endif
            @if ($this->mine && $article->status === ArticleStatus::Draft && ! $article->published_at && $article->review_round === 0)
                <flux:button size="sm" variant="ghost" icon="trash" wire:click="discard" wire:confirm="{{ __('Delete this draft?') }}">{{ __('Delete draft') }}</flux:button>
            @endif
        </div>
    @endif

    @if ($article->status === ArticleStatus::InReview)
        <flux:callout icon="clock" class="mb-6"
            :text="__('Waiting for review (round :round): :count of :needed approvals.', ['round' => $article->review_round, 'count' => $this->reviews->where('round', $article->review_round)->where('decision', 'approved')->count(), 'needed' => ManageArticles::APPROVALS_NEEDED])" />
    @endif

    @if ($article->summary)
        <p class="mb-4 text-base text-zinc-600 dark:text-zinc-300">{{ $article->summary }}</p>
    @endif
    @if ($article->image_path)
        <figure class="mb-6" data-test="article-image">
            <img src="{{ route('articles.image', $article) }}?v={{ substr(md5($article->image_path), 0, 8) }}" alt="{{ $article->image_caption ?? $article->title }}" class="w-full rounded-lg">
            @if ($article->image_caption)
                <figcaption class="mt-2 text-center text-sm text-zinc-500">{{ $article->image_caption }}</figcaption>
            @endif
        </figure>
    @endif
    <div class="article-body mb-6">{!! $article->bodyHtml() !!}</div>
    @if ($article->keywords)
        <div class="mb-8 flex flex-wrap gap-1">
            @foreach ($article->keywords as $keyword)
                <flux:badge size="sm">{{ $keyword }}</flux:badge>
            @endforeach
        </div>
    @endif

    @if ($this->seesWebsite)
        @php($latest = $article->latestVersion())
        <flux:card class="mb-8 space-y-2" data-test="website-status">
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading class="me-auto">{{ __('On the website') }}</flux:heading>
                @if (CmsClient::enabled() && $article->cms_sent_at)
                    <flux:button size="xs" variant="ghost" icon="arrow-path" wire:click="checkWebsite">{{ __('Check status') }}</flux:button>
                @endif
                @if (CmsClient::enabled() && $article->status === ArticleStatus::Published && ($article->cms_error || ! $article->cms_sent_at || $article->cms_sent_version !== $latest?->version))
                    <flux:button size="xs" icon="paper-airplane" wire:click="resend" data-test="resend">{{ __('Send again') }}</flux:button>
                @endif
            </div>
            @if (! CmsClient::enabled())
                <flux:text class="text-sm">{{ __('SIAKAD is not connected to the website yet; the academic office sets this up.') }}</flux:text>
            @elseif (! $article->cms_sent_at && ! $article->cms_error)
                <flux:text class="text-sm">{{ __('Being sent to the website editors…') }}</flux:text>
            @else
                @if ($article->cmsStatusLabel())
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <flux:badge size="sm" :color="match ($article->cms_status) { 'approved' => 'green', 'rejected' => 'red', 'withdrawn' => 'zinc', default => 'blue' }">{{ $article->cmsStatusLabel() }}</flux:badge>
                        @if ($article->cms_public_url)
                            <flux:link :href="$article->cms_public_url" target="_blank" class="text-sm">{{ __('Open on the website') }}</flux:link>
                        @endif
                    </div>
                @endif
                @if ($article->cms_status === 'rejected' && $article->cms_review_note)
                    <flux:text class="text-sm">{{ __("Editors' note: :note", ['note' => $article->cms_review_note]) }}</flux:text>
                @endif
                @if ($article->cms_changes_pending)
                    <flux:text class="text-sm">{{ __('Your latest changes wait for the editors; the website shows the earlier version until then.') }}</flux:text>
                @endif
                @if ($article->cms_sent_at)
                    <flux:text class="text-xs">{{ __('Version :version sent :time', ['version' => $article->cms_sent_version, 'time' => $article->cms_sent_at->diffForHumans()]) }}@if ($article->cms_checked_at) · {{ __('checked :time', ['time' => $article->cms_checked_at->diffForHumans()]) }}@endif</flux:text>
                @endif
            @endif
            @if ($article->cms_error)
                <flux:callout variant="danger" icon="exclamation-triangle" :text="$article->cms_error" />
            @endif
        </flux:card>
    @endif

    @if ($this->canReview)
        <flux:card class="mb-8 space-y-3" data-test="review-form">
            <flux:heading>{{ __('Your review') }}</flux:heading>
            <flux:radio.group wire:model="reviewCategory" :label="__('Category')" variant="segmented" size="sm" data-test="review-category">
                @foreach (ArticleCategory::cases() as $case)
                    <flux:radio :value="$case->value" :label="$case->label()" />
                @endforeach
            </flux:radio.group>
            <flux:text class="text-xs">{{ __('When you approve, you may put the article in another category; the author is told.') }}</flux:text>
            <flux:textarea wire:model="reviewNote" :label="__('Note for the author')" rows="3" :description:trailing="__('Required when you ask for changes.')" />
            <flux:error name="reviewNote" />
            <flux:error name="review" />
            <div class="flex flex-wrap gap-2">
                <flux:button variant="primary" icon="check" wire:click="review(true)" data-test="approve">{{ __('Approve') }}</flux:button>
                <flux:button icon="arrow-uturn-left" wire:click="review(false)" data-test="request-changes">{{ __('Ask for changes') }}</flux:button>
            </div>
        </flux:card>
    @endif

    @if (! $this->authorIsMuhadhir && $this->reviews->isNotEmpty() && ($this->mine || ManageArticles::isMuhadhir(auth()->user()) || auth()->user()->hasRole(Role::Admin, Role::Superadmin, Role::AcademicMonitor)))
        <flux:heading class="mb-2">{{ __('Reviews') }}</flux:heading>
        <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
            @foreach ($this->reviews as $review)
                <div wire:key="review-{{ $review->id }}" class="px-4 py-3 text-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ $review->reviewer->name }}</span>
                        <flux:badge size="sm" :color="$review->approved() ? 'green' : 'amber'">{{ $review->approved() ? __('Approved') : __('Changes asked') }}</flux:badge>
                        <span class="text-xs text-zinc-500">{{ __('Round :round', ['round' => $review->round]) }} · {{ $review->created_at->translatedFormat('j M Y H:i') }}</span>
                    </div>
                    @if ($review->category)
                        <div class="mt-1 text-xs text-zinc-500">{{ __('Moved to :category', ['category' => $review->category->label()]) }}</div>
                    @endif
                    @if ($review->note)
                        <div class="mt-1 whitespace-pre-line text-zinc-600 dark:text-zinc-300">{{ $review->note }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</section>
