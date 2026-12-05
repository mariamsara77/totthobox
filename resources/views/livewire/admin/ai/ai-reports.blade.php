<?php

use App\Jobs\ScanContentForAi;
use App\Models\AiContentReport;
use App\Services\AiDetection\AiContentScanner;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('components.layouts.admin')] class extends Component {
    use WithPagination;

    #[Url(except: '')] public string $search = '';
    #[Url(except: '')] public string $verdict = '';
    #[Url(except: '')] public string $type = '';
    #[Url(except: '')] public string $status = '';
    #[Url] public string $sort = 'score_desc';
    public ?int $expanded = null;
    public string $notice = '';

    public function updated($name): void
    {
        if (in_array($name, ['search', 'verdict', 'type', 'status', 'sort'])) {
            $this->resetPage();
        }
    }

    public function toggle(int $id): void
    {
        $this->expanded = $this->expanded === $id ? null : $id;
    }

    public function rescan(int $id): void
    {
        $r = AiContentReport::findOrFail($id);
        ScanContentForAi::dispatch($r->modelClass(), $r->reportable_id, true);
        $this->notice = 'রিস্ক্যান queue-তে পাঠানো হয়েছে (queue worker চালু থাকতে হবে)।';
    }

    public function approve(int $id): void
    {
        app(AiContentScanner::class)->approve(AiContentReport::findOrFail($id), auth()->id());
        $this->notice = 'মানুষের লেখা হিসেবে অনুমোদিত; আগের status ফিরিয়ে দেওয়া হয়েছে।';
    }

    public function flag(int $id): void
    {
        $ok = app(AiContentScanner::class)->flag(AiContentReport::findOrFail($id), ignoreWhen: true);
        $this->notice = $ok
            ? 'কনটেন্ট pending/inactive করা হয়েছে।'
            : 'কিছু বদলানো হয়নি (আগেই action নেওয়া, বা এই model শুধু রিপোর্ট-মোডে)।';
    }

    public function restore(int $id): void
    {
        app(AiContentScanner::class)->restore(AiContentReport::findOrFail($id));
        $this->notice = 'আগের status ফিরিয়ে দেওয়া হয়েছে।';
    }

    public function exportCsv()
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Type', 'ID', 'Title', 'AI %', 'Verdict', 'Language', 'Words', 'Pending', 'Approved', 'Scanned at']);
            $this->query()->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r->shortType(),
                        $r->reportable_id,
                        $r->title,
                        $r->score,
                        $r->verdict,
                        $r->language,
                        $r->word_count,
                        $r->actioned_at ? 'yes' : 'no',
                        $r->is_whitelisted ? 'yes' : 'no',
                        $r->scanned_at,
                    ]);
                }
            });
            fclose($out);
        }, config('ai_detection.admin.export_name', 'ai-content-report') . '-' . now()->format('Ymd-His') . '.csv');
    }

    protected function query()
    {
        return AiContentReport::query()
            ->when($this->search, fn($q) => $q->where('title', 'like', '%' . $this->search . '%'))
            ->when($this->verdict, fn($q) => $q->where('verdict', $this->verdict))
            ->when($this->type, fn($q) => $q->where('reportable_type', $this->type))
            ->when($this->status === 'actioned', fn($q) => $q->whereNotNull('actioned_at'))
            ->when($this->status === 'whitelisted', fn($q) => $q->where('is_whitelisted', true))
            ->when($this->sort === 'score_asc', fn($q) => $q->orderBy('score'))
            ->when($this->sort === 'latest', fn($q) => $q->orderByDesc('scanned_at'))
            ->when(! in_array($this->sort, ['score_asc', 'latest']), fn($q) => $q->orderByDesc('score'));
    }

    public function with(): array
    {
        return [
            'reports' => $this->query()->paginate(15),
            'types'   => AiContentReport::query()->distinct()->pluck('reportable_type'),
            'stats'   => [
                'total'    => AiContentReport::count(),
                'ai'       => AiContentReport::where('verdict', 'ai')->count(),
                'mixed'    => AiContentReport::where('verdict', 'mixed')->count(),
                'actioned' => AiContentReport::whereNotNull('actioned_at')->count(),
                'avg'      => (int) round(AiContentReport::whereNotNull('score')->avg('score') ?? 0),
            ],
        ];
    }
}; ?>

@php
$badge = [
'ai' => ['AI-সম্ভাব্য', 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'],
'mixed' => ['মিশ্র', 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'],
'human' => ['মানুষের লেখা', 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'],
'too_short' => ['খুব ছোট', 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300'],
];
$bar = fn ($s) => $s >= 70 ? 'bg-red-500' : ($s >= 50 ? 'bg-amber-500' : 'bg-green-500');
@endphp

<div class="mx-auto max-w-7xl space-y-6 p-4 md:p-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">AI Content Detection রিপোর্ট</h1>
            <p class="text-sm text-gray-500">Stylometry → Repetition → Phrases → Structure → Ollama (ধাপে ধাপে স্ক্যান)
            </p>
        </div>
        <button wire:click="exportCsv"
            class="rounded-lg border px-4 py-2 text-sm hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">
            CSV ডাউনলোড
        </button>
    </div>

    @if ($notice)
    <div class="rounded-lg bg-blue-50 p-3 text-sm text-blue-700 dark:bg-blue-900/30 dark:text-blue-200">{{ $notice }}
    </div>
    @endif

    <div class="grid grid-cols-2 gap-4 md:grid-cols-5">
        @foreach ([['মোট স্ক্যান', $stats['total']], ['AI-সম্ভাব্য', $stats['ai']], ['মিশ্র', $stats['mixed']],
        ['Pending করা হয়েছে', $stats['actioned']], ['গড় AI %', $stats['avg'] . '%']] as $card)
        <div class="rounded-xl border p-4 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ $card[0] }}</div>
            <div class="mt-1 text-2xl font-semibold">{{ $card[1] }}</div>
        </div>
        @endforeach
    </div>

    <div class="flex flex-wrap gap-3">
        <input wire:model.live.debounce.400ms="search" type="search" placeholder="টাইটেল খুঁজুন..."
            class="w-64 rounded-lg border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900">
        <select wire:model.live="verdict"
            class="rounded-lg border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900">
            <option value="">সব verdict</option>
            <option value="ai">AI-সম্ভাব্য</option>
            <option value="mixed">মিশ্র</option>
            <option value="human">মানুষের লেখা</option>
            <option value="too_short">খুব ছোট</option>
        </select>
        <select wire:model.live="type"
            class="rounded-lg border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900">
            <option value="">সব model</option>
            @foreach ($types as $t)
            <option value="{{ $t }}">{{ config('ai_detection.models.' . $t . '.label', class_basename($t)) }}</option>
            @endforeach
        </select>
        <select wire:model.live="status"
            class="rounded-lg border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900">
            <option value="">সব অবস্থা</option>
            <option value="actioned">Pending করা হয়েছে</option>
            <option value="whitelisted">অনুমোদিত</option>
        </select>
        <select wire:model.live="sort"
            class="rounded-lg border px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900">
            <option value="score_desc">AI % বেশি আগে</option>
            <option value="score_asc">AI % কম আগে</option>
            <option value="latest">সর্বশেষ স্ক্যান</option>
        </select>
    </div>

    <div class="overflow-x-auto rounded-xl border dark:border-gray-700">
        <table class="w-full text-left text-sm">
            <thead class="bg-gray-50 text-xs uppercase text-gray-500 dark:bg-gray-800">
                <tr>
                    <th class="p-3">কনটেন্ট</th>
                    <th class="p-3">AI %</th>
                    <th class="p-3">Verdict</th>
                    <th class="p-3">অবস্থা</th>
                    <th class="p-3">স্ক্যান</th>
                    <th class="p-3 text-right">অ্যাকশন</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($reports as $r)
                <tr wire:key="r-{{ $r->id }}" class="border-t dark:border-gray-700">
                    <td class="p-3">
                        <button wire:click="toggle({{ $r->id }})" class="text-left font-medium hover:underline">
                            {{ $r->title ?: '(শিরোনাম নেই)' }}
                        </button>
                        <div class="text-xs text-gray-500">{{ $r->typeLabel() }} · #{{ $r->reportable_id }} ·
                            {{ $r->word_count }} শব্দ · {{ $r->language }}</div>
                    </td>
                    <td class="w-40 p-3">
                        @if ($r->score !== null)
                        <div class="mb-1 text-xs font-semibold">{{ $r->score }}%</div>
                        <div class="h-2 rounded bg-gray-200 dark:bg-gray-700">
                            <div class="h-2 rounded {{ $bar($r->score) }}" style="width: {{ $r->score }}%"></div>
                        </div>
                        @else
                        <span class="text-gray-400">—</span>
                        @endif
                    </td>
                    <td class="p-3">
                        <span
                            class="rounded-full px-2 py-1 text-xs {{ $badge[$r->verdict][1] ?? '' }}">{{ $badge[$r->verdict][0] ?? $r->verdict }}</span>
                    </td>
                    <td class="p-3 text-xs">
                        @if ($r->actioned_at) <div class="text-red-600">Pending/Inactive করা</div> @endif
                        @if ($r->is_whitelisted) <div class="text-green-600">অনুমোদিত</div> @endif
                        @if (! $r->actioned_at && ! $r->is_whitelisted) <span class="text-gray-400">—</span> @endif
                    </td>
                    <td class="p-3 text-xs text-gray-500">
                        {{ $r->scanned_at?->diffForHumans() }}<br>({{ $r->scan_count }} বার)</td>
                    <td class="space-x-1 p-3 text-right">
                        <button wire:click="rescan({{ $r->id }})"
                            class="rounded border px-2 py-1 text-xs hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">রিস্ক্যান</button>
                        @if ($r->actioned_at)
                        <button wire:click="restore({{ $r->id }})"
                            class="rounded border px-2 py-1 text-xs hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">ফিরিয়ে
                            দিন</button>
                        @elseif ($r->verdict !== 'too_short')
                        <button wire:click="flag({{ $r->id }})" wire:confirm="এই কনটেন্ট pending/inactive করবেন?"
                            class="rounded border border-red-300 px-2 py-1 text-xs text-red-600 hover:bg-red-50">Pending
                            করুন</button>
                        @endif
                        @if (! $r->is_whitelisted)
                        <button wire:click="approve({{ $r->id }})"
                            class="rounded bg-green-600 px-2 py-1 text-xs text-white hover:bg-green-700">মানুষের
                            লেখা</button>
                        @endif
                    </td>
                </tr>

                @if ($expanded === $r->id)
                <tr wire:key="d-{{ $r->id }}" class="bg-gray-50 dark:bg-gray-900/50">
                    <td colspan="6" class="p-4">
                        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                            @foreach ($r->layers ?? [] as $l)
                            <div class="rounded-lg border bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
                                <div class="flex items-center justify-between text-sm font-medium">
                                    <span>{{ $l['label'] }}</span>
                                    <span>{{ $l['score'] !== null ? $l['score'] . '%' : 'বাদ' }}</span>
                                </div>
                                @if ($l['score'] !== null)
                                <div class="my-2 h-1.5 rounded bg-gray-200 dark:bg-gray-700">
                                    <div class="h-1.5 rounded {{ $bar($l['score']) }}"
                                        style="width: {{ $l['score'] }}%"></div>
                                </div>
                                @endif
                                <div class="text-xs text-gray-500">weight: {{ $l['weight'] }}</div>
                                @if (! empty($l['metrics']))
                                <div class="mt-1 text-xs text-gray-500">
                                    @foreach ($l['metrics'] as $k => $v)
                                    <span class="mr-2">{{ $k }}: {{ is_bool($v) ? ($v ? 'yes' : 'no') : $v }}</span>
                                    @endforeach
                                </div>
                                @endif
                                @if (! empty($l['notes']))
                                <ul class="mt-2 list-disc pl-4 text-xs">
                                    @foreach ($l['notes'] as $n) <li>{{ $n }}</li> @endforeach
                                </ul>
                                @endif
                            </div>
                            @endforeach
                        </div>
                    </td>
                </tr>
                @endif
                @empty
                <tr>
                    <td colspan="6" class="p-8 text-center text-gray-500">এখনো কোনো রিপোর্ট নেই।
                        <code>php artisan ai:scan --sync --dry --limit=50</code> চালান।</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $reports->links() }}
</div>