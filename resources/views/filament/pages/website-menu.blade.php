<x-filament-panels::page>
    <style>
        .wm-grid{display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:1.25rem;align-items:start}
        @media (max-width:1100px){.wm-grid{grid-template-columns:1fr}}
        .wm-row{display:flex;align-items:center;gap:.5rem;padding:.45rem .6rem;border:1px solid rgb(var(--gray-200));border-radius:.6rem;background:#fff;margin-bottom:.35rem}
        .dark .wm-row{background:rgb(var(--gray-900));border-color:rgb(var(--gray-700))}
        .wm-row input.wm-title{flex:1;min-width:0;border:1px solid transparent;border-radius:.4rem;padding:.3rem .45rem;font-weight:600;background:transparent}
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
        .wm-in{width:100%;border:1px solid rgb(var(--gray-300));border-radius:.5rem;padding:.45rem .6rem;font-size:.875rem;background:transparent}
        .dark .wm-in{border-color:rgb(var(--gray-600))}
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
        <x-filament::button icon="heroicon-o-cloud-arrow-up" wire:click="save" :disabled="! $menuId">{{ __('Save to website') }}</x-filament::button>
        @if ($dirty)<span class="wm-dirty">● {{ __('Unsaved changes') }}</span>@endif
        @if ($siteUrl)<a href="{{ $siteUrl }}" target="_blank" style="font-size:.85rem;color:rgb(var(--primary-600))">{{ __('Open website') }} ↗</a>@endif
    </div>

    <div class="wm-grid">
        <x-filament::section :heading="__('Menu structure') . ' (' . count($items) . ')'">
            @forelse ($items as $i => $r)
                <div class="wm-row" wire:key="row-{{ $r['key'] }}" style="margin-left:{{ $r['depth'] * 28 }}px">
                    <input class="wm-title" type="text" wire:model.blur="items.{{ $i }}.title" title="{{ $r['original'] ? __('Original name') . ': ' . $r['original'] : '' }}">
                    @if ($r['type'] === 'custom')
                        <input class="wm-in wm-url" style="max-width:200px;padding:.2rem .4rem" type="text" wire:model.blur="items.{{ $i }}.url">
                    @endif
                    <span class="wm-kind">{{ $r['kind'] }}</span>
                    <div class="wm-btns">
                        <button type="button" wire:click="moveUp('{{ $r['key'] }}')" title="{{ __('Up') }}"><x-filament::icon icon="heroicon-m-arrow-up" class="h-4 w-4"/></button>
                        <button type="button" wire:click="moveDown('{{ $r['key'] }}')" title="{{ __('Down') }}"><x-filament::icon icon="heroicon-m-arrow-down" class="h-4 w-4"/></button>
                        <button type="button" wire:click="outdent('{{ $r['key'] }}')" title="{{ __('One level out') }}"><x-filament::icon icon="heroicon-m-arrow-left" class="h-4 w-4"/></button>
                        <button type="button" wire:click="indent('{{ $r['key'] }}')" title="{{ __('Under the item above (sub-item)') }}"><x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4"/></button>
                        <button type="button" class="del" wire:click="remove('{{ $r['key'] }}')" title="{{ __('Remove') }}"><x-filament::icon icon="heroicon-m-trash" class="h-4 w-4"/></button>
                    </div>
                </div>
            @empty
                <p style="color:rgb(var(--gray-500))">{{ $error ? '' : __('The menu is empty. Add items on the right.') }}</p>
            @endforelse
        </x-filament::section>

        <div style="display:grid;gap:1.25rem">
            <x-filament::section :heading="__('Add to menu')">
                <div style="display:grid;gap:.6rem">
                    <select wire:model.live="addGroup" class="wm-in">
                        @foreach ($sources as $s)<option value="{{ $s['key'] }}">{{ $s['label'] }} ({{ $s['n'] }})</option>@endforeach
                    </select>
                    <input type="search" class="wm-in" wire:model.live.debounce.300ms="addSearch" placeholder="{{ __('Search…') }}">
                    <div class="wm-list">
                        @forelse ($list as $it)
                            @php($pk = ($group['type'] ?? '') === 'post_type_archive' ? 'a:' . $it['object'] : (string) $it['id'])
                            <label wire:key="pick-{{ $addGroup }}-{{ $pk }}"><input type="checkbox" wire:model="addPick.{{ $pk }}"> <span>{{ $it['path'] ?? $it['title'] }}</span></label>
                        @empty
                            <p style="color:rgb(var(--gray-500));font-size:.85rem;padding:.4rem">{{ __('Nothing found.') }}</p>
                        @endforelse
                    </div>
                    <x-filament::button color="gray" icon="heroicon-o-plus" wire:click="addPicked">{{ __('Add selected') }}</x-filament::button>
                </div>
            </x-filament::section>

            <x-filament::section :heading="__('Custom link')">
                <div style="display:grid;gap:.6rem">
                    <input type="text" class="wm-in" wire:model="customTitle" placeholder="{{ __('Name in the menu') }}">
                    <input type="text" class="wm-in" wire:model="customUrl" placeholder="https://… {{ __('or') }} /kontakt/">
                    <x-filament::button color="gray" icon="heroicon-o-link" wire:click="addCustom">{{ __('Add link') }}</x-filament::button>
                </div>
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
