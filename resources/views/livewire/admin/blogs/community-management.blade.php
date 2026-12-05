<?php

use Livewire\Volt\Component;
use App\Models\CommunityPost;
use App\Models\CommunityAnswer;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\{Computed, Validate, Layout};
use Intervention\Image\Laravel\Facades\Image;

new #[Layout('components.layouts.admin')] class extends Component {
    use WithFileUploads, WithPagination;

    public ?int $postId = null;

    #[Validate('required|in:question,article')]
    public string $type = 'question';

    #[Validate('required|min:5|max:255')]
    public string $title = '';

    #[Validate('required|min:3|max:255')]
    public string $slug = '';

    #[Validate('nullable|string|max:100')]
    public ?string $category_slug = null;

    public string $tagsInput = '';

    #[Validate('required|in:draft,pending,published,rejected')]
    public string $status = 'published';

    public bool $is_featured = false;
    public bool $is_solved = false;

    #[Validate('nullable|string')]
    public string $body = '';

    // Existing media items (id, url, is_existing) + TemporaryUploadedFile items
    public array $images = [];

    public string $viewType = 'active';
    public string $typeFilter = 'all';
    public string $search = '';

    // Answers drawer/modal state
    public ?int $inspectingPostId = null;
    public string $inspectingPostTitle = '';
    public string $replyBody = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedViewType(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTitle($value): void
    {
        if (! $this->postId) {
            $base = Str::slug($value);
            $this->slug = $base !== '' ? $base : 'post-' . Str::lower(Str::random(6));
        }
    }

    #[Computed]
    public function posts()
    {
        return ($this->viewType === 'trashed' ? CommunityPost::onlyTrashed() : CommunityPost::query())
            ->with(['author:id,name', 'media'])
            ->when($this->typeFilter !== 'all', fn($q) => $q->where('type', $this->typeFilter))
            ->when($this->search, function ($q) {
                $term = trim($this->search);
                $q->where(function ($sub) use ($term) {
                    $sub->where('title', 'like', "%{$term}%")
                        ->orWhere('category_slug', 'like', "%{$term}%");
                });
            })
            ->latest('published_at')
            ->latest()
            ->paginate(10);
    }

    #[Computed]
    public function inspectingPost(): ?CommunityPost
    {
        if (! $this->inspectingPostId) {
            return null;
        }

        return CommunityPost::withTrashed()
            ->with([
                'author:id,name',
                'answers' => fn($q) => $q->with(['author:id,name', 'replies.author:id,name'])
                    ->whereNull('parent_id')
                    ->orderByDesc('is_accepted')
                    ->orderByDesc('votes_count')
                    ->latest(),
            ])
            ->find($this->inspectingPostId);
    }

    public function showCreateForm(): void
    {
        $this->resetValidation();
        $this->reset([
            'postId',
            'type',
            'title',
            'slug',
            'category_slug',
            'tagsInput',
            'status',
            'is_featured',
            'is_solved',
            'body',
            'images',
        ]);
        $this->type = 'question';
        $this->status = 'published';
        $this->dispatch('modal-show', name: 'community-post-form');
    }

    public function showEditForm(int $id): void
    {
        $this->resetValidation();
        $this->reset(['images']);

        $post = CommunityPost::withTrashed()
            ->with(['media'])
            ->findOrFail($id);

        $this->postId = $post->id;
        $this->type = $post->type;
        $this->title = $post->title;
        $this->slug = $post->slug;
        $this->category_slug = $post->category_slug;
        $this->tagsInput = implode(', ', $post->tags ?? []);
        $this->status = $post->status;
        $this->is_featured = (bool) $post->is_featured;
        $this->is_solved = (bool) $post->is_solved;
        $this->body = (string) $post->body;

        $this->images = $post->getMedia('community_images')
            ->map(fn($m) => [
                'id' => $m->id,
                'url' => $m->hasGeneratedConversion('thumb') ? $m->getUrl('thumb') : $m->getUrl(),
                'is_existing' => true,
            ])
            ->toArray();

        $this->dispatch('modal-show', name: 'community-post-form');
    }

    public function removeImage(string $propertyName, int $index): void
    {
        $file = $this->{$propertyName}[$index] ?? null;

        if (! $file) {
            return;
        }

        if (is_array($file) && ! empty($file['is_existing']) && $this->postId) {
            $post = CommunityPost::withTrashed()->findOrFail($this->postId);
            $post->deleteMedia($file['id']);
        }

        unset($this->{$propertyName}[$index]);
        $this->{$propertyName} = array_values($this->{$propertyName});
    }

    public function save(): void
    {
        $uniqueRule = $this->postId
            ? 'unique:community_posts,slug,' . $this->postId
            : 'unique:community_posts,slug';

        $this->validate([
            'type' => 'required|in:question,article',
            'title' => 'required|min:5|max:255',
            'slug' => "required|min:3|max:255|{$uniqueRule}",
            'category_slug' => 'nullable|string|max:100',
            'status' => 'required|in:draft,pending,published,rejected',
            'body' => 'required|min:10',
        ]);

        $newImages = array_filter(
            $this->images,
            fn($img) => $img instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile
        );

        if (! empty($newImages)) {
            $validator = Validator::make(
                ['new_uploads' => $newImages],
                [
                    'new_uploads' => 'array|max:6',
                    'new_uploads.*' => 'image|mimes:jpg,jpeg,png,webp|max:5120',
                ],
                [
                    'new_uploads.max' => 'You can upload maximum 6 images.',
                    'new_uploads.*.image' => 'The file must be an image.',
                    'new_uploads.*.max' => 'Each image must not exceed 5MB.',
                ]
            );

            if ($validator->fails()) {
                $this->addError('images', $validator->errors()->first());
                return;
            }
        }

        $tags = collect(explode(',', $this->tagsInput))
            ->map(fn($t) => Str::lower(trim($t)))
            ->filter()
            ->unique()
            ->take(5)
            ->values()
            ->all();

        $plainText = trim(preg_replace('/\s+/', ' ', strip_tags($this->body)));
        $excerpt = Str::limit($plainText, 220);
        $words = str_word_count($plainText);
        $readingTime = max(1, (int) ceil($words / 200));

        $existingPost = $this->postId ? CommunityPost::withTrashed()->find($this->postId) : null;
        $publishedAt = $this->status === 'published'
            ? ($existingPost?->published_at ?? now())
            : null;

        $post = CommunityPost::updateOrCreate(
            ['id' => $this->postId],
            [
                'user_id' => $existingPost?->user_id ?? auth()->id(),
                'type' => $this->type,
                'title' => trim($this->title),
                'slug' => Str::slug($this->slug) ?: Str::slug($this->title),
                'body' => $this->body,
                'excerpt' => $excerpt,
                'category_slug' => $this->category_slug ? Str::slug($this->category_slug) : null,
                'tags' => $tags,
                'status' => $this->status,
                'is_featured' => $this->is_featured,
                'is_solved' => $this->type === 'question' ? $this->is_solved : false,
                'reading_time_minutes' => $readingTime,
                'published_at' => $publishedAt,
            ]
        );

        if (! empty($newImages)) {
            foreach ($newImages as $file) {
                $fileName = Str::slug($post->title) . '-totthobox-community-' . Str::lower(Str::random(6)) . '.webp';

                $processed = Image::read($file->getRealPath());
                $processed->toWebp(85)->save($file->getRealPath());

                $post->addMedia($file->getRealPath())
                    ->usingFileName($fileName)
                    ->usingName("{$post->title} - Totthobox Community")
                    ->toMediaCollection('community_images');
            }
        }

        $this->dispatch('modal-close', name: 'community-post-form');
        $this->dispatch('toast', variant: 'success', heading: 'সফল', text: 'কমিউনিটি পোস্ট সংরক্ষিত হয়েছে।');
        $this->reset(['postId', 'images']);
    }

    public function openAnswersModal(int $postId): void
    {
        $post = CommunityPost::withTrashed()->findOrFail($postId);
        $this->inspectingPostId = $post->id;
        $this->inspectingPostTitle = $post->title;
        $this->replyBody = '';
        $this->dispatch('modal-show', name: 'community-answers-modal');
    }

    public function addAdminAnswer(): void
    {
        $this->validate([
            'replyBody' => 'required|min:3|max:5000',
        ]);

        if (! $this->inspectingPostId) {
            return;
        }

        $post = CommunityPost::withTrashed()->findOrFail($this->inspectingPostId);

        CommunityAnswer::create([
            'community_post_id' => $post->id,
            'user_id' => auth()->id(),
            'body' => trim($this->replyBody),
            'status' => 'published',
        ]);

        $post->increment('comments_count');
        $this->replyBody = '';
        $this->dispatch('toast', variant: 'success', text: 'উত্তর যুক্ত করা হয়েছে।');
    }

    public function markAccepted(int $answerId): void
    {
        $answer = CommunityAnswer::findOrFail($answerId);
        $post = CommunityPost::withTrashed()->findOrFail($answer->community_post_id);

        CommunityAnswer::where('community_post_id', $post->id)->update(['is_accepted' => false]);
        $answer->update(['is_accepted' => true]);

        $post->update([
            'is_solved' => true,
            'accepted_answer_id' => $answer->id,
        ]);

        $this->dispatch('toast', variant: 'success', text: 'সেরা উত্তর হিসেবে নির্ধারিত হয়েছে।');
    }

    public function deleteAnswer(int $answerId): void
    {
        $answer = CommunityAnswer::findOrFail($answerId);
        $post = CommunityPost::withTrashed()->find($answer->community_post_id);

        if ($post && $post->accepted_answer_id === $answer->id) {
            $post->update([
                'accepted_answer_id' => null,
                'is_solved' => false,
            ]);
        }

        $answer->delete();

        if ($post && $post->comments_count > 0) {
            $post->decrement('comments_count');
        }

        $this->dispatch('toast', variant: 'warning', text: 'উত্তরটি মুছে ফেলা হয়েছে।');
    }

    public function delete(int $id): void
    {
        CommunityPost::find($id)?->delete();
        $this->dispatch('toast', variant: 'warning', text: 'Item moved to trash.');
    }

    public function restore(int $id): void
    {
        CommunityPost::onlyTrashed()->findOrFail($id)->restore();
        $this->dispatch('toast', variant: 'success', text: 'Item restored successfully.');
    }

    public function forceDelete(int $id): void
    {
        $post = CommunityPost::onlyTrashed()->findOrFail($id);
        $post->clearMediaCollection('community_images');
        $post->forceDelete();
        $this->dispatch('toast', variant: 'error', text: 'Item deleted permanently.');
    }
}; ?>

<div>
    {{-- Header --}}
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4 mb-6">
        <div>
            <flux:heading size="xl">Community Hub Management</flux:heading>
            <flux:subheading>Manage community questions, articles, answers, and moderation status.</flux:subheading>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <flux:radio.group wire:model.live="typeFilter" variant="segmented" size="sm">
                <flux:radio value="all" label="All" />
                <flux:radio value="question" label="Questions" />
                <flux:radio value="article" label="Articles" />
            </flux:radio.group>

            <flux:radio.group wire:model.live="viewType" variant="segmented" size="sm">
                <flux:radio value="active" label="Active" />
                <flux:radio value="trashed" label="Trash" />
            </flux:radio.group>

            <flux:button wire:click="showCreateForm" icon="plus" variant="primary" size="sm">
                Create New
            </flux:button>
        </div>
    </div>

    {{-- Search --}}
    <div class="mb-4">
        <flux:input wire:model.live.debounce.400ms="search" placeholder="Search by title or category..."
            icon="magnifying-glass" />
    </div>

    {{-- Table --}}
    <flux:table :paginate="$this->posts">
        <flux:table.columns>
            <flux:table.column>Media</flux:table.column>
            <flux:table.column>Title & Author</flux:table.column>
            <flux:table.column>Type & Status</flux:table.column>
            <flux:table.column>Engagement</flux:table.column>
            <flux:table.column align="end">Action</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->posts as $item)
            <flux:table.row :key="$item->id">
                <flux:table.cell>
                    @php
                    $mediaItems = $item->getMedia('community_images');
                    @endphp

                    @if ($mediaItems->isNotEmpty())
                    <flux:avatar.group>
                        @foreach ($mediaItems->take(3) as $media)
                        <flux:avatar
                            src="{{ $media->hasGeneratedConversion('thumb') ? $media->getUrl('thumb') : $media->getUrl() }}"
                            size="sm" />
                        @endforeach
                        @if ($mediaItems->count() > 3)
                        <flux:avatar initials="+{{ $mediaItems->count() - 3 }}" size="sm" />
                        @endif
                    </flux:avatar.group>
                    @else
                    <flux:avatar initials="{{ Str::initials($item->title) }}" size="sm" />
                    @endif
                </flux:table.cell>

                <flux:table.cell>
                    <div class="font-medium">{{ $item->title }}</div>
                    <div class="text-xs text-zinc-500">
                        by {{ $item->author?->name ?? 'Member' }}
                        @if ($item->category_slug)
                        • {{ $item->category_slug }}
                        @endif
                    </div>
                </flux:table.cell>

                <flux:table.cell>
                    <div class="flex flex-wrap gap-1">
                        <flux:badge size="sm" :color="$item->type === 'question' ? 'blue' : 'purple'" variant="subtle">
                            {{ ucfirst($item->type) }}
                        </flux:badge>

                        @php
                        $statusColor = match ($item->status) {
                        'published' => 'green',
                        'pending' => 'amber',
                        'rejected' => 'red',
                        default => 'zinc',
                        };
                        @endphp
                        <flux:badge size="sm" :color="$statusColor" variant="subtle">
                            {{ ucfirst($item->status) }}
                        </flux:badge>

                        @if ($item->type === 'question' && $item->is_solved)
                        <flux:badge size="sm" color="emerald" variant="subtle">Solved</flux:badge>
                        @endif
                    </div>
                </flux:table.cell>

                <flux:table.cell>
                    <div class="text-xs text-zinc-600 dark:text-zinc-300">
                        Votes: <span class="font-medium">{{ $item->votes_count }}</span> •
                        Replies: <span class="font-medium">{{ $item->comments_count }}</span> •
                        Views: <span class="font-medium">{{ $item->views_count }}</span>
                    </div>
                </flux:table.cell>

                <flux:table.cell align="end">
                    @if ($viewType === 'active')
                    <flux:button variant="ghost" size="sm" icon="chat-bubble-left-right"
                        wire:click="openAnswersModal({{ $item->id }})" />
                    <flux:button variant="ghost" size="sm" icon="pencil-square"
                        wire:click="showEditForm({{ $item->id }})" />
                    <flux:button variant="ghost" size="sm" icon="trash" color="red" wire:confirm="Are you sure?"
                        wire:click="delete({{ $item->id }})" />
                    @else
                    @can('restore data')
                    <flux:button variant="ghost" size="sm" icon="arrow-path" color="green"
                        wire:click="restore({{ $item->id }})" />
                    @endcan
                    @can('permanent delete')
                    <flux:button variant="ghost" size="sm" icon="x-mark" color="red" wire:confirm="Permanent delete?"
                        wire:click="forceDelete({{ $item->id }})" />
                    @endcan
                    @endif
                </flux:table.cell>
            </flux:table.row>
            @empty
            <flux:table.row>
                <flux:table.cell colspan="5" class="text-center py-10 text-zinc-400">
                    No community posts found.
                </flux:table.cell>
                </flux:row>
                @endforelse
        </flux:table.rows>
    </flux:table>

    {{-- Create / Edit Modal Form --}}
    <flux:modal name="community-post-form" class="md:w-[55rem]">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $postId ? 'Edit Community Post' : 'Create Community Post' }}
                </flux:heading>
                <flux:subheading>Publish a question or article in the unified community hub.</flux:subheading>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <flux:select wire:model.live="type" label="Post Type">
                    <flux:select.option value="question">Question (Q&A)</flux:select.option>
                    <flux:select.option value="article">Article / Experience</flux:select.option>
                </flux:select>

                <flux:select wire:model="status" label="Moderation Status">
                    <flux:select.option value="published">Published</flux:select.option>
                    <flux:select.option value="pending">Pending</flux:select.option>
                    <flux:select.option value="draft">Draft</flux:select.option>
                    <flux:select.option value="rejected">Rejected</flux:select.option>
                </flux:select>

                <flux:input wire:model="category_slug" label="Category Slug"
                    placeholder="e.g. passport, tech, career" />
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <flux:input wire:model.live="title" label="Title" placeholder="Enter question or article title..." />
                <flux:input wire:model="slug" label="Slug" placeholder="auto-generated" />
            </div>

            <flux:input wire:model="tagsInput" label="Tags (comma separated, max 5)"
                placeholder="seo, laravel, bangladesh" />

            <div class="flex flex-wrap gap-6">
                <flux:checkbox wire:model="is_featured" label="Featured Post" />
                @if ($type === 'question')
                <flux:checkbox wire:model="is_solved" label="Marked as Solved" />
                @endif
            </div>

            <div wire:ignore>
                <flux:editor wire:model="body" label="Content / Details" />
            </div>

            {{-- Multiple Image Upload --}}
            <div>
                <flux:label>Images (Multiple)</flux:label>
                <div class="mt-2">
                    <flux:file-upload wire:model="images" multiple />
                </div>
                @error('images')
                <p class="text-sm text-red-500 mt-1">{{ $message }}</p>
                @enderror

                @if (! empty($images))
                <div class="grid grid-cols-3 md:grid-cols-6 gap-3 mt-4">
                    @foreach ($images as $index => $img)
                    <div class="relative rounded-lg border border-zinc-400/25 overflow-hidden p-1">
                        <img src="{{ is_array($img) ? $img['url'] : $img->temporaryUrl() }}" alt="Preview"
                            class="h-20 w-full object-cover rounded" />
                        <button type="button" wire:click="removeImage('images', {{ $index }})"
                            class="mt-1 w-full text-xs text-red-500 hover:underline">
                            Remove
                        </button>
                    </div>
                    @endforeach
                </div>
                @endif
            </div>

            <div class="flex justify-end gap-4 pt-6 border-t border-zinc-400/25">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">
                    Save Changes
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Answers & Replies Modal --}}
    <flux:modal name="community-answers-modal" class="md:w-[50rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Answers & Discussion</flux:heading>
                <flux:subheading>{{ $inspectingPostTitle }}</flux:subheading>
            </div>

            <form wire:submit="addAdminAnswer" class="space-y-3">
                <flux:textarea wire:model="replyBody" rows="3" placeholder="Write an official or helpful answer..." />
                <div class="flex justify-end">
                    <flux:button type="submit" variant="primary" size="sm">Post Answer</flux:button>
                </div>
            </form>

            @php
            $activePost = $this->inspectingPost;
            @endphp

            <div class="space-y-3 max-h-96 overflow-y-auto pr-1">
                @forelse ($activePost?->answers ?? [] as $ans)
                <div wire:key="ans-{{ $ans->id }}" class="p-3 rounded-lg border border-zinc-400/25 space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <div class="text-xs text-zinc-500">
                            <span
                                class="font-medium text-zinc-800 dark:text-zinc-200">{{ $ans->author?->name ?? 'User' }}</span>
                            • Votes: {{ $ans->votes_count }}
                            @if ($ans->is_accepted)
                            <flux:badge size="sm" color="emerald" variant="subtle" class="ml-1">Accepted</flux:badge>
                            @endif
                        </div>
                        <div class="flex items-center gap-1">
                            @if ($activePost?->type === 'question' && ! $ans->is_accepted)
                            <flux:button size="xs" variant="ghost" wire:click="markAccepted({{ $ans->id }})">
                                Accept
                            </flux:button>
                            @endif
                            <flux:button size="xs" variant="ghost" color="red" icon="trash"
                                wire:confirm="Delete this answer?" wire:click="deleteAnswer({{ $ans->id }})" />
                        </div>
                    </div>
                    <div class="text-sm">{!! nl2br(e(strip_tags($ans->body))) !!}</div>
                </div>
                @empty
                <p class="text-sm text-zinc-400 text-center py-6">No answers yet.</p>
                @endforelse
            </div>
        </div>
    </flux:modal>
</div>