@props(['progress'])

{{-- The stages of a Tanya Hukum question (after-deploy v2 D70) and what it waits for. --}}
@php
    $steps = [__('Discussion'), __('Final answer'), __('Approval'), __('Sent to the website')];
    $current = ['discussion' => 0, 'answer' => 1, 'approval' => 2, 'sending' => 3, 'sent' => 4][$progress->stage];
@endphp
<div {{ $attributes->class('space-y-3') }} data-test="legal-progress" data-stage="{{ $progress->stage }}">
    <ol class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4">
        @foreach ($steps as $index => $label)
            <li @class([
                'flex items-center gap-2 border-t-2 pt-2 text-sm',
                'border-green-600 text-zinc-700 dark:border-green-500 dark:text-zinc-300' => $index < $current,
                'border-[var(--color-accent)] font-medium' => $index === $current,
                'border-zinc-200 text-zinc-500 dark:border-zinc-700 dark:text-zinc-400' => $index > $current,
            ]) @if ($index === $current) aria-current="step" @endif>
                @if ($index < $current)
                    <flux:icon.check variant="micro" class="shrink-0 text-green-600 dark:text-green-500" />
                @else
                    <span class="shrink-0 tabular-nums">{{ $index + 1 }}.</span>
                @endif
                <span>{{ $label }}</span>
            </li>
        @endforeach
    </ol>
    @if ($progress->problem)
        <flux:callout variant="danger" icon="exclamation-triangle" :text="$progress->waitsFor" />
    @else
        <flux:text class="text-sm">{{ $progress->waitsFor }}</flux:text>
    @endif
</div>
