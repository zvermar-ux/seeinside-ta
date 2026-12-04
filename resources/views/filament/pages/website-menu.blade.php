<x-filament-panels::page>
    <style>
        .wm-grid{display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:1.25rem;align-items:start}
        @media (max-width:1100px){.wm-grid{grid-template-columns:1fr}}
        .wm-row{display:flex;align-items:center;gap:.4rem;padding:.35rem .5rem;border:1px solid rgb(var(--gray-300));border-radius:.35rem;background:rgb(var(--gray-50));margin-bottom:.4rem;max-width:560px}
        .wm-row:hover{border-color:rgb(var(--gray-400));background:#fff}
        .dark .wm-row{background:rgb(var(--gray-900));border-color:rgb(var(--gray-700))}
        .wm-row input.wm-title{flex:1 1 140px;font-size:.9rem;min-width:0;border:1px solid transparent;border-radius:.4rem;padding:.3rem .45rem;font-weight:600;background:transparent}
        .wm-row input.wm-title:hover,.wm-row input.wm-title:focus{border-color:rgb(var(--gray-300));background:rgb(var(--gray-50))}
        .dark .wm-row input.wm-title:focus{background:rgb(var(--gray-800))}
        .wm-kind{font-size:.72rem;color:rgb(var(--gray-500));white-space:nowrap;max-width:150px;overflow:hidden;text-overflow:ellipsis}
        .wm-url{font-size:.72rem;color:rgb(var(--gray-500));max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .wm-btns{display:flex;gap:.15rem}
        .wm-btns button{width:28px;height:28px;border-radius:.4rem;display:grid;place-items:center;color:rgb(var(--gray-500))}
        .wm-btns button:hover{background:rgb(var(--gray-100));color:rgb(var(--primary-600))}
        .dark .wm-btns button:hover{background:rgb(var(--gray-800))}
        .wm-btns button.del:hover{color:rgb(var(--danger-600))}
        .wm-list{max-height:380px;overflow:auto;border:1px solid rgb(var(--gray-200));border-radius:.5rem;padding:.35rem}
        .dark .wm-list{border-color:rgb(var(--gray-700))}
        .wm-list label{display:flex;gap:.5rem;align-items:flex-start;padding:.25rem .35rem;border-radius:.35rem;font-size:.85rem;cursor:pointer}
        .wm-list label:hover{background:rgb(var(--gray-50))}
        .dark .wm-list label:hover{background:rgb(var(--gray-800))}
        .wm-in{width:100%;border:1px solid rgb(var(--gray-300));border-radius:.5rem;padding:.45rem .6rem;font-size:.875rem;background-color:transparent}
        select.wm-in{background-repeat:no-repeat!important;background-position:right .55rem center!important;background-size:1.1em!important;padding-right:2.1rem}
        .dark .wm-in{border-color:rgb(var(--gray-600))}
        .wm-row{position:relative;cursor:grab}
        .wm-row.is-sub{background:#fff}
        .wm-row[data-d="0"]{border-left:3px solid rgb(var(--primary-500))}
        .wm-fold{width:24px;height:24px;display:grid;place-items:center;border-radius:.35rem;color:rgb(var(--gray-500));flex:none}
        .wm-fold:hover{background:rgb(var(--gray-100))}
        .wm-fold.is-leaf{visibility:hidden}
        .wm-kids{font-size:.72rem;font-weight:600;padding:.1rem .5rem;border-radius:999px;background:rgb(var(--primary-50));color:rgb(var(--primary-700));white-space:nowrap}
        .wm-kind small{color:rgb(var(--gray-400))}
        .wm-row.is-dragging{opacity:.4}
        .wm-row.is-over-before::before,.wm-row.is-over-after::after{content:"";position:absolute;left:var(--wm-d,0);right:0;height:3px;border-radius:3px;background:rgb(var(--primary-500))}
        .wm-row.is-over-before::before{top:-4px}.wm-row.is-over-after::after{bottom:-4px}
        .wm-handle{color:rgb(var(--gray-400));cursor:grab;display:grid;place-items:center}
        .wm-auto{display:inline-flex;align-items:center;gap:.25rem;font-size:.72rem;font-weight:600;padding:.2rem .5rem;border-radius:999px;border:1px solid rgb(var(--gray-300));color:rgb(var(--gray-500));white-space:nowrap}
        .wm-auto.is-on{background:rgb(var(--primary-50));border-color:rgb(var(--primary-400));color:rgb(var(--primary-700))}
        .dark .wm-auto.is-on{background:rgb(var(--primary-950))}
        .wm-dirty{color:rgb(var(--warning-600));font-weight:600;font-size:.85rem}
    </style>

    <p style="color:rgb(var(--gray-500));margin-top:-1rem">
        {{ __('The main menu of your website. It is loaded fresh from WordPress every time you open this page, so changes made in WordPress show here too. Rename an item by clicking its name, use the arrows to order and nest it, then click "Save to website".') }}
    </p>

    @if ($error)
        <div style="padding:.8rem 1rem;border-radius:.6rem;background:rgb(var(--danger-50));color:rgb(var(--danger-700));border:1px solid rgb(var(--danger-200))">{{ $error }}</div>
    @endif

    <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center">
        @if ($clients->count() > 1)
            <select wire:model.live="clientId" class="wm-in" style="width:auto">
                @foreach ($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach
            </select>
        @endif
        @if (count($menus) > 1)
            <select wire:model.live="menuId" class="wm-in" style="width:auto">
                @foreach ($menus as $m)<option value="{{ $m['id'] }}">{{ $m['name'] }}@if($m['locations']) ({{ implode(', ', $m['locations']) }})@endif</option>@endforeach
            </select>
        @endif
        <x-filament::button color="gray" icon="heroicon-o-arrow-path" wire:click="load" onclick="if ({{ $dirty ? 'true' : 'false' }} && !confirm(@js(__('Unsaved changes will be lost. Load the menu from the website again?')))) { event.stopImmediatePropagation(); return false; }">{{ __('Load from website') }}</x-filament::button>
        <x-filament::button color="gray" icon="heroicon-o-square-2-stack" wire:click="mergeDuplicates" wire:confirm="{{ __('Merge destinations / places / groups with the same name (e.g. two „Црна Гора“) into one? The one in use stays; offers and sub-items of the others move to it, the others are deleted. This cannot be undone.') }}">{{ __('Merge duplicates') }}</x-filament::button>
        <x-filament::button color="gray" icon="heroicon-o-map" wire:click="buildStructure" wire:confirm="{{ __('Make the destinations and resorts of the plan in Groups & destinations (Лето 2027: Грција › Халкидики Касандра …, Зима 26/27: Србија › Копаоник …)? Existing ones are used, only the missing ones are made, even without offers.') }}">{{ __('Make destinations as the plan') }}</x-filament::button>
        <x-filament::button color="gray" icon="heroicon-o-sparkles" wire:click="applyPlan" wire:confirm="{{ __('Arrange the menu as: Аранжмани · Апартмани · Лето 2027 · Зима 26/27 · Хотели · Настани · Визи · Авиобилети · First Minute? Items that are not in the plan are left out. Nothing is saved until you click „Save to website“.') }}">{{ __('Arrange as the plan') }}</x-filament::button>
        <x-filament::button icon="heroicon-o-cloud-arrow-up" wire:click="save" :disabled="! $menuId">{{ __('Save to website') }}</x-filament::button>
        @if ($dirty)<span class="wm-dirty">● {{ __('Unsaved changes') }}</span>@endif
        @if ($siteUrl)<a href="{{ $siteUrl }}" target="_blank" style="font-size:.85rem;color:rgb(var(--primary-600))">{{ __('Open website') }} ↗</a>@endif
    </div>

    <div class="wm-grid">
        <x-filament::section :heading="__('Menu structure') . ' (' . count($items) . ')'">
            <p style="color:rgb(var(--gray-500));font-size:.8rem;margin:-.3rem 0 .6rem">{{ __('Drag an item by its handle: up / down to order it, a bit to the right to put it under the item above (sub-item), to the left to take it out.') }}</p>
            <div x-data="{
                    drag: null, over: null, where: 'after', depth: 0,
                    folded: (() => { try { return JSON.parse(localStorage.getItem('wm-folded2') || 'null'); } catch (e) { return null; } })() ?? [],
                    isFolded(k) { return this.folded.includes(k); },
                    hidden(anc) { return anc.some(k => this.folded.includes(k)); },
                    fold(k) { this.folded = this.isFolded(k) ? this.folded.filter(x => x !== k) : [...this.folded, k]; this.keep(); },
                    foldAll(on) { this.folded = on ? @js(collect($tree)->filter(fn ($t) => $t['kids'] > 0)->keys()->values()) : []; this.keep(); },
                    keep() { try { localStorage.setItem('wm-folded2', JSON.stringify(this.folded)); } catch (e) {} },
                    start(e, key) { this.drag = key; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', key); },
                    move(e, key, d) {
                        if (! this.drag) return;
                        e.preventDefault();
                        const r = e.currentTarget.getBoundingClientRect(), left = this.$refs.list.getBoundingClientRect().left;
                        this.where = e.clientY < r.top + r.height / 2 ? 'before' : 'after';
                        this.depth = Math.max(0, Math.round((e.clientX - left - 40) / 32));
                        this.over = key;
                    },
                    drop() { if (this.drag && this.over && this.drag !== this.over) { $wire.dropItem(this.drag, this.over, this.where, this.depth); } this.drag = this.over = null; },
                    end() { this.drag = this.over = null; },
                }" x-ref="list" @dragend="end()" @wm-unfold.window="folded = folded.filter(x => x !== $event.detail.key); keep()">
            <div style="display:flex;gap:.5rem;margin-bottom:.6rem">
                <x-filament::button size="xs" color="gray" icon="heroicon-m-chevron-double-up" @click="foldAll(true)">{{ __('Collapse all') }}</x-filament::button>
                <x-filament::button size="xs" color="gray" icon="heroicon-m-chevron-double-down" @click="foldAll(false)">{{ __('Expand all') }}</x-filament::button>
            </div>
            @forelse ($items as $i => $r)
                @php($auto = str_contains(' '.($r['classes'] ?? '').' ', ' sta-auto-dest '))
                @php($t = $tree[$r['key']] ?? ['anc' => [], 'kids' => 0, 'parent' => null])
                <div class="wm-row {{ $r['depth'] ? 'is-sub' : '' }}" wire:key="row-{{ $r['key'] }}" data-d="{{ min(1, (int) $r['depth']) }}" style="margin-left:{{ $r['depth'] * 32 }}px" x-show="! hidden(@js($t['anc']))"
                     draggable="true" @dragstart="start($event, '{{ $r['key'] }}')" @dragover="move($event, '{{ $r['key'] }}', {{ (int) $r['depth'] }})" @drop.prevent="drop()"
                     :class="{ 'is-dragging': drag === '{{ $r['key'] }}', 'is-over-before': over === '{{ $r['key'] }}' && where === 'before', 'is-over-after': over === '{{ $r['key'] }}' && where === 'after' }"
                     :style="over === '{{ $r['key'] }}' ? { '--wm-d': (depth * 32 - {{ $r['depth'] * 32 }}) + 'px' } : {}">
                    <span class="wm-handle" title="{{ __('Drag') }}"><x-filament::icon icon="heroicon-m-bars-3" class="h-4 w-4"/></span>
                    @if ($t['kids'])
                        <button type="button" class="wm-fold" @click="fold('{{ $r['key'] }}')" :title="isFolded('{{ $r['key'] }}') ? @js(__('Show the sub-items')) : @js(__('Hide the sub-items'))">
                            <span x-show="isFolded('{{ $r['key'] }}')"><x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4"/></span>
                            <span x-show="! isFolded('{{ $r['key'] }}')"><x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4"/></span>
                        </button>
                    @else
                        <span class="wm-fold is-leaf"></span>
                    @endif
                    <input class="wm-title" type="text" wire:model.blur="items.{{ $i }}.title" title="{{ $r['original'] ? __('Original name') . ': ' . $r['original'] : '' }}" draggable="false" @dragstart.prevent.stop>
                    @if ($r['type'] === 'custom')
                        <input class="wm-in wm-url" style="flex:0 1 170px;min-width:90px;padding:.2rem .4rem" type="text" wire:model.blur="items.{{ $i }}.url" draggable="false" @dragstart.prevent.stop>
                    @endif
                    @if ($t['kids'])<span class="wm-kids" x-show="isFolded('{{ $r['key'] }}')">{{ trans_choice(':count sub-item|:count sub-items', $t['kids']) }}</span>@endif
                    <span class="wm-kind">{{ $r['kind'] }}</span>
                    @if (\App\Filament\Pages\WebsiteMenu::canAuto($r))
                        <button type="button" class="wm-auto {{ $auto ? 'is-on' : '' }}" wire:click="toggleAuto('{{ $r['key'] }}')" title="{{ __('The countries and destinations with offers are listed under this item by themselves (new ones too).') }}">
                            <x-filament::icon icon="heroicon-m-sparkles" class="h-4 w-4"/> {{ __('Destinations automatically') }}
                        </button>
                    @endif
                    <div class="wm-btns">
                        <button type="button" class="del" wire:click="remove('{{ $r['key'] }}')" title="{{ __('Remove') }}"><x-filament::icon icon="heroicon-m-trash" class="h-4 w-4"/></button>
                    </div>
                </div>
            @empty
                <p style="color:rgb(var(--gray-500))">{{ $error ? '' : __('The menu is empty. Add items on the right.') }}</p>
            @endforelse
            </div>
        </x-filament::section>

        <div style="display:grid;gap:1.25rem">
            <x-filament::section :heading="__('Add to menu')">
                <div style="display:grid;gap:.6rem">
                    <select wire:model.live="addGroup" class="wm-in">
                        @foreach ($sources as $s)<option value="{{ $s['key'] }}">{{ $s['label'] }} ({{ $s['n'] }})</option>@endforeach
                    </select>
                    @if (($group['type'] ?? '') === 'taxonomy')
                        <select wire:model="addOnly" class="wm-in" title="{{ __('E.g. Greece only for apartments: the destination page then shows only its apartments.') }}">
                            <option value="">{{ __('Show all offers of it') }}</option>
                            @foreach (\App\Filament\Pages\WebsiteMenu::onlyOptions() as $k => $l)<option value="{{ $k }}">{{ __('Show') }} {{ $l }}</option>@endforeach
                        </select>
                    @endif
                    <input type="search" class="wm-in" wire:model.live.debounce.300ms="addSearch" placeholder="{{ __('Search…') }}">
                    <div class="wm-list">
                        @forelse ($list as $it)
                            @php($pk = $it['pk'])
                            <label wire:key="pick-{{ $addGroup }}-{{ $pk }}"><input type="checkbox" wire:model="addPick.k{{ $pk }}"> <span>{{ $it['path'] ?? $it['title'] }}</span></label>
                        @empty
                            <p style="color:rgb(var(--gray-500));font-size:.85rem;padding:.4rem">{{ __('Nothing found.') }}</p>
                        @endforelse
                    </div>
                    <label style="font-size:.8rem;color:rgb(var(--gray-500));margin-bottom:-.35rem">{{ __('Where in the menu') }}</label>
                    <select wire:model="addParent" class="wm-in">
                        <option value="">{{ __('At the end, as a main item') }}</option>
                        @foreach ($this->parentOptions() as $k => $l)<option value="{{ $k }}">{{ __('Under') }}: {{ $l }}</option>@endforeach
                    </select>
                    <x-filament::button color="gray" icon="heroicon-o-plus" wire:click="addPicked">{{ __('Add selected') }}</x-filament::button>
                </div>
            </x-filament::section>

            <x-filament::section :heading="__('Custom link')">
                <div style="display:grid;gap:.6rem">
                    <input type="text" class="wm-in" wire:model="customTitle" placeholder="{{ __('Name in the menu') }}">
                    <input type="text" class="wm-in" wire:model="customUrl" placeholder="https://… {{ __('or') }} /kontakt/">
                    <label style="font-size:.8rem;color:rgb(var(--gray-500));margin-bottom:-.35rem">{{ __('Where in the menu') }}</label>
                    <select wire:model="addParent" class="wm-in">
                        <option value="">{{ __('At the end, as a main item') }}</option>
                        @foreach ($this->parentOptions() as $k => $l)<option value="{{ $k }}">{{ __('Under') }}: {{ $l }}</option>@endforeach
                    </select>
                    <x-filament::button color="gray" icon="heroicon-o-link" wire:click="addCustom">{{ __('Add link') }}</x-filament::button>
                </div>
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
