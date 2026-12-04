<x-filament-panels::page>
    <style>
        .he-card{border:1px solid rgb(var(--gray-200));border-radius:.9rem;background:#fff;overflow:hidden}
        .dark .he-card{background:rgb(var(--gray-900));border-color:rgb(var(--gray-700))}
        .he-head{display:flex;align-items:center;gap:.75rem;padding:.9rem 1.1rem;cursor:pointer}
        .he-head h3{font-weight:700;font-size:1rem;margin:0;flex:1;min-width:0}
        .he-num{width:28px;height:28px;border-radius:50%;display:grid;place-items:center;background:rgb(var(--primary-600));color:#fff;font-weight:700;font-size:.85rem;flex:none}
        .he-badge{font-size:.72rem;padding:.15rem .55rem;border-radius:999px;background:rgb(var(--gray-100));color:rgb(var(--gray-600));white-space:nowrap}
        .dark .he-badge{background:rgb(var(--gray-800));color:rgb(var(--gray-300))}
        .he-badge.is-dirty{background:rgb(var(--warning-100));color:rgb(var(--warning-700))}
        .he-body{border-top:1px solid rgb(var(--gray-200));padding:1.1rem;display:grid;gap:1rem}
        .dark .he-body{border-color:rgb(var(--gray-700))}
        .he-grid{display:grid;grid-template-columns:150px 1fr 1fr;gap:.5rem .75rem;align-items:center}
        .he-grid label{font-size:.85rem;color:rgb(var(--gray-600));font-weight:600}
        .dark .he-grid label{color:rgb(var(--gray-300))}
        .he-in{width:100%;border:1px solid rgb(var(--gray-300));border-radius:.5rem;padding:.45rem .6rem;font-size:.875rem;background:transparent}
        .dark .he-in{border-color:rgb(var(--gray-600))}
        .he-items{display:grid;gap:.4rem}
        .he-item{display:flex;align-items:center;gap:.6rem;padding:.4rem .5rem;border:1px solid rgb(var(--gray-200));border-radius:.6rem;background:rgb(var(--gray-50));cursor:grab}
        .dark .he-item{background:rgb(var(--gray-800));border-color:rgb(var(--gray-700))}
        .he-item img,.he-noimg{width:54px;height:40px;object-fit:cover;border-radius:.35rem;flex:none;background:rgb(var(--gray-200))}
        .he-item .t{flex:1;min-width:0;font-weight:600;font-size:.88rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .he-item .k{font-size:.72rem;color:rgb(var(--gray-500));white-space:nowrap}
        .he-item.is-over{outline:2px solid rgb(var(--primary-500))}
        .he-item.is-dragging{opacity:.4}
        .he-res{max-height:300px;overflow:auto;display:grid;gap:.3rem;border:1px solid rgb(var(--gray-200));border-radius:.6rem;padding:.4rem}
        .dark .he-res{border-color:rgb(var(--gray-700))}
        .he-res button{display:flex;align-items:center;gap:.6rem;text-align:left;padding:.3rem .4rem;border-radius:.45rem;width:100%}
        .he-res button:hover{background:rgb(var(--primary-50))}
        .dark .he-res button:hover{background:rgb(var(--gray-800))}
        .he-two{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
        @media (max-width:900px){.he-grid{grid-template-columns:1fr}.he-two{grid-template-columns:1fr}}
    </style>

    <p style="color:rgb(var(--gray-500));margin-top:-1rem">
        {{ __('The lists on the homepage of your website, in their order on the page. Change the texts and choose which offers or hotels each list shows and in which order (drag them). "Save" puts it on the website at once. The design stays as it is made in Elementor.') }}
    </p>

    @if ($error)
        <div style="padding:.8rem 1rem;border-radius:.6rem;background:rgb(var(--danger-50));color:rgb(var(--danger-700));border:1px solid rgb(var(--danger-200))">{{ $error }}</div>
    @endif

    <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center">
        @if ($clients->count() > 1)
            <select wire:model.live="clientId" class="he-in" style="width:auto">
                @foreach ($clients as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach
            </select>
        @endif
        <x-filament::button color="gray" icon="heroicon-o-arrow-path" wire:click="load">{{ __('Load from website') }}</x-filament::button>
        @if ($siteUrl)<a href="{{ $siteUrl }}" target="_blank" style="font-size:.85rem;color:rgb(var(--primary-600))">{{ __('Open website') }} ↗</a>@endif
        @if ($frontEdit)<a href="{{ $frontEdit }}" target="_blank" style="font-size:.85rem;color:rgb(var(--gray-500))">{{ __('Design of the page (Elementor)') }} ↗</a>@endif
    </div>

    @php($home = array_values(array_filter($lists, fn ($l) => $l['home'])))
    @php($others = array_values(array_filter($lists, fn ($l) => ! $l['home'])))

    @foreach ([$home, $showOthers ? $others : []] as $gi => $group)
        @if ($gi === 1 && $others)
            <h3 style="font-weight:700;margin-top:.5rem">{{ __('Other lists (pages, menus)') }}</h3>
        @endif
        @foreach ($group as $l)
            @php($i = array_search($l['id'], array_column($lists, 'id')))
            @php($id = (int) $l['id'])
            <div class="he-card" wire:key="list-{{ $id }}">
                <div class="he-head" wire:click="toggle({{ $id }})">
                    @if ($l['home'])<span class="he-num">{{ array_search($id, array_column($home, 'id')) + 1 }}</span>@endif
                    <h3>{{ $l['title']['mk'] ?: $l['name'] }} <small style="font-weight:400;color:rgb(var(--gray-500))">· {{ $l['name'] }} · #{{ $id }}</small></h3>
                    <span class="he-badge">{{ $l['layout_label'] }}</span>
                    <span class="he-badge">{{ $l['source_label'] }}</span>
                    <span class="he-badge">{{ count($l['pick']) ? trans_choice(':count chosen|:count chosen', count($l['pick'])) : __('automatic') }}</span>
                    @if (! empty($dirty[$id]))<span class="he-badge is-dirty">● {{ __('Unsaved changes') }}</span>@endif
                    <x-filament::icon :icon="$open === $id ? 'heroicon-m-chevron-up' : 'heroicon-m-chevron-down'" class="h-5 w-5"/>
                </div>
                @if ($open === $id)
                    <div class="he-body">
                        <div class="he-grid">
                            <span></span><label>МК</label><label>EN</label>
                            @foreach (['eyebrow' => __('Small text above'), 'title' => __('Title'), 'highlight' => __('Title – coloured part'), 'subtitle' => __('Subtitle'), 'link_text' => __('Button text')] as $k => $label)
                                <label>{{ $label }}</label>
                                <input class="he-in" wire:model.blur="lists.{{ $i }}.{{ $k }}.mk">
                                <input class="he-in" wire:model.blur="lists.{{ $i }}.{{ $k }}.en">
                            @endforeach
                            <label>{{ __('Button link') }}</label>
                            <input class="he-in" style="grid-column:span 2" wire:model.blur="lists.{{ $i }}.link_url" placeholder="https://… {{ __('or') }} /aranzmani/">
                            <label>{{ __('What the list shows') }}</label>
                            <select class="he-in" wire:model.live="lists.{{ $i }}.source">
                                @foreach ($sources as $s)<option value="{{ $s['key'] }}">{{ $s['label'] }}</option>@endforeach
                            </select>
                            <div style="display:flex;align-items:center;gap:.5rem"><label style="white-space:nowrap">{{ __('How many') }}</label><input class="he-in" type="number" min="1" max="100" style="max-width:90px" wire:model.blur="lists.{{ $i }}.limit"></div>
                        </div>

                        <div class="he-two">
                            <div>
                                <h4 style="font-weight:700;margin-bottom:.4rem">{{ __('Chosen offers (in this order)') }}</h4>
                                @if (! count($l['pick']))
                                    <p style="color:rgb(var(--gray-500));font-size:.85rem">{{ __('None chosen: the list shows the offers by itself (in the "Order on the website" set in the app). Choose some on the right to show only them.') }}</p>
                                @endif
                                <div class="he-items" x-data="{ drag: null, over: null }">
                                    @foreach ($l['pick'] as $p)
                                        <div class="he-item" wire:key="p-{{ $id }}-{{ $p['key'] }}" draggable="true" data-key="{{ $p['key'] }}"
                                             @dragstart="drag = '{{ $p['key'] }}'" @dragend="drag = over = null" @dragover.prevent="over = '{{ $p['key'] }}'"
                                             @drop.prevent="if (drag && drag !== over) { const keys = [...$el.parentElement.querySelectorAll('[data-key]')].map(x => x.dataset.key).filter(k => k !== drag); keys.splice(keys.indexOf(over) + ($event.offsetY > $el.offsetHeight / 2 ? 1 : 0), 0, drag); $wire.reorder({{ $id }}, keys); } drag = over = null"
                                             :class="{ 'is-dragging': drag === '{{ $p['key'] }}', 'is-over': over === '{{ $p['key'] }}' && drag !== over }">
                                            <x-filament::icon icon="heroicon-m-bars-3" class="h-4 w-4" style="color:rgb(var(--gray-400))"/>
                                            @if ($p['image'])<img src="{{ $p['image'] }}" alt="" loading="lazy">@else<span class="he-noimg"></span>@endif
                                            <span class="t">{{ $p['title'] }}</span><span class="k">{{ $p['kind'] }}</span>
                                            <button type="button" wire:click="removeItem({{ $id }}, '{{ $p['key'] }}')" title="{{ __('Remove') }}"><x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4"/></button>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                            <div>
                                <h4 style="font-weight:700;margin-bottom:.4rem">{{ __('Add') }}</h4>
                                <input class="he-in" type="search" wire:model.live.debounce.400ms="search.{{ $id }}" placeholder="{{ __('Search by name…') }}" x-init="$wire.findFor({{ $id }})">
                                <div class="he-res" style="margin-top:.5rem">
                                    @forelse ($results[$id] ?? [] as $r)
                                        <button type="button" wire:key="r-{{ $id }}-{{ $r['key'] }}" wire:click="addItem({{ $id }}, '{{ $r['key'] }}')">
                                            @if ($r['image'])<img src="{{ $r['image'] }}" alt="" style="width:46px;height:34px;object-fit:cover;border-radius:.3rem">@else<span class="he-noimg" style="width:46px;height:34px"></span>@endif
                                            <span style="flex:1;min-width:0;font-size:.85rem">{{ $r['title'] }}</span>
                                            <span class="k" style="font-size:.7rem;color:rgb(var(--gray-500))">{{ $r['kind'] }}</span>
                                            <x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" style="color:rgb(var(--primary-600))"/>
                                        </button>
                                    @empty
                                        <p style="color:rgb(var(--gray-500));font-size:.85rem;padding:.3rem">{{ __('Nothing found.') }}</p>
                                    @endforelse
                                </div>
                            </div>
                        </div>
                        <div><x-filament::button icon="heroicon-o-cloud-arrow-up" wire:click="save({{ $id }})">{{ __('Save to website') }}</x-filament::button></div>
                    </div>
                @endif
            </div>
        @endforeach
    @endforeach

    @if ($others)
        <div><x-filament::button color="gray" wire:click="$toggle('showOthers')">{{ $showOthers ? __('Hide the other lists') : __('Show the other lists') . ' (' . count($others) . ')' }}</x-filament::button></div>
    @endif
</x-filament-panels::page>
