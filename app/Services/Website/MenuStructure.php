<?php

namespace App\Services\Website;

use App\Enums\GroupType;
use App\Models\Group;
use Illuminate\Support\Collection;

/**
 * The structure of the menu plan (Лето 2027 / Зима 26/27 → countries → resorts) made in Groups & destinations.
 * What already exists is used (also "Лефкада" for "Остров Лефкада"), only the missing ones are made.
 * The groups get the list "Destinations in the website menu", so they show in the menu even without offers.
 */
class MenuStructure
{
    public const PLAN = [
        ['re' => '/^лето\s*(20)?27/u', 'name' => 'Лето 2027', 'dest' => [
            'Грција' => ['Олимписка ривиера', 'Халкидики Касандра', 'Халкидики Ситонија', 'Халкидики Атос', 'Остров Лефкада', 'Остров Скијатос'],
            'Албанија' => ['Саранда', 'Ксамил', 'Драч', 'Шенгин'],
            'Турција' => ['Анталија', 'Кушадаси', 'Измир'],
            'Црна Гора' => ['Будва', 'Сутоморе'],
            'Кипар' => ['Агиа Напа', 'Протарас'],
            'Египет' => ['Хургада', 'Шарм ел Шеик'],
            'Тунис' => ['Монастир', 'Џерба'],
            'Италија' => [],
            'Македонија' => ['Охрид', 'Пелистер'],
        ]],
        ['re' => '/^зима\s*(26\s*\/\s*27|2026\s*\/\s*2027)/u', 'name' => 'Зима 26/27', 'dest' => [
            'Србија' => ['Копаоник', 'Златибор', 'Стара планина'],
            'Бугарија' => ['Банско', 'Боровец', 'Пампорово'],
            'Италија' => [],
            'Австрија' => [],
            'Македонија' => [],
        ]],
    ];

    protected Collection $all;

    public array $log = [];

    public function __construct(protected int $agencyId, protected bool $apply = true) {}

    public function run(): array
    {
        $this->all = Group::withoutGlobalScopes()->where('agency_id', $this->agencyId)->get();
        foreach (self::PLAN as $g) {
            $group = $this->all->first(fn ($x) => $x->type === GroupType::Group && preg_match($g['re'], $this->norm($x->display_name)))
                ?? $this->make(GroupType::Group, $g['name'], null);
            $ids = [];
            foreach ($g['dest'] as $country => $resorts) {
                $d = $this->find(GroupType::Destination, $country) ?? $this->make(GroupType::Destination, $country, null);
                $ids[] = $d->id;
                foreach ($resorts as $r) {
                    $ids[] = ($this->adopt($d, $r) ?? $this->findUnder($d, $r) ?? $this->make(GroupType::Place, $r, $d))->id;
                }
            }
            $ids = array_values(array_unique(array_filter($ids)));
            // hidden ones (not active) are not sent to the website: Црна Гора off → Будва showed as a country of its own
            foreach (array_merge([$group->id], $ids) as $id) {
                $this->activate($this->all->firstWhere('id', $id));
            }
            // what was added by hand stays after them – not an older pick of the same name (a duplicate "Црна Гора")
            $planNames = [];
            foreach ($ids as $id) {
                $x = $this->all->firstWhere('id', $id);
                $x && $planNames[$this->short($x->display_name)] = true;
            }
            $old = array_values(array_filter(array_map('intval', (array) ($group->menu_destination_ids ?? [])), fn ($id) => $this->all->contains('id', $id)));
            $old = array_values(array_filter($old, fn ($id) => in_array($id, $ids, true) || ! isset($planNames[$this->short((string) $this->all->firstWhere('id', $id)?->display_name)])));
            $before = array_map('intval', (array) ($group->menu_destination_ids ?? []));
            // the chosen ones first in the plan order; what was added by hand stays after them
            $merged = array_values(array_unique(array_merge($ids, $old)));
            if ($merged !== $before) {
                $this->log[] = '✓ '.$group->display_name.': '.count($ids).' '.__('destinations / places in the menu');
                if ($this->apply && $group->exists) {
                    $group->menu_destination_ids = $merged;
                    $group->save();
                }
            }
        }

        if ($this->apply) {   // the website gets the destinations again (also when nothing changed here)
            \App\Services\Website\WebsiteNotifier::metaChanged($this->agencyId);
        }

        return $this->log;
    }

    /** switches on the group and its parents when they are not active */
    protected function activate(?Group $g): void
    {
        $seen = [];
        for (; $g && ! isset($seen[$g->id]); $g = $g->parent_id ? $this->all->firstWhere('id', $g->parent_id) : null) {
            $seen[$g->id] = true;
            if ($g->exists && ! $g->is_active) {
                $this->log[] = '● '.$g->display_name.': '.__('was not active – switched on');
                if ($this->apply) {
                    $g->is_active = true;
                    $g->save();
                }
            }
        }
    }

    protected function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }

    /** the name without "Остров" / "Халкидики" … : "Лефкада" */
    protected function short(string $s): string
    {
        return $this->norm(preg_replace('/^(остров|халкидики|полуостров)\s+/iu', '', trim($s)));
    }

    protected function find(GroupType $type, string $name): ?Group
    {
        return $this->best($this->all->filter(fn ($x) => $x->type === $type && $this->norm($x->display_name) === $this->norm($name)));
    }

    /** Of more records with the same name: the one in use (active, with sub-items and offers) */
    protected function best(Collection $list): ?Group
    {
        if ($list->count() > 1) {
            $this->log[] = '⚠ '.__('Same name more times').': '.$list->first()->display_name.' (#'.$list->pluck('id')->implode(', #').')';
        }

        return $list->sortByDesc(fn ($x) => [(int) $x->is_active, $this->uses($x)])->first();
    }

    protected function uses(Group $g): int
    {
        if (! $g->exists) {
            return 0;
        }
        $n = $this->all->where('parent_id', $g->id)->count() * 10;
        foreach ([\App\Models\Accommodation::class, \App\Models\Tour::class] as $m) {
            $n += $m::withoutGlobalScopes()->where(fn ($q) => $q->where('destination_id', $g->id)->orWhere('place_id', $g->id))->count();
        }
        $n += \App\Models\Event::withoutGlobalScopes()->where('destination_id', $g->id)->count();

        return $n;
    }

    /** a destination / place with this name (or its short name) under the country */
    protected function findUnder(Group $country, string $name): ?Group
    {
        $names = array_unique([$this->norm($name), $this->short($name)]);
        foreach ([fn ($x) => $this->norm($x->display_name), fn ($x) => $this->short($x->display_name)] as $key) {
            $hit = $this->best($this->all->filter(fn ($x) => $x->id !== $country->id && in_array($x->type, [GroupType::Destination, GroupType::Place], true)
                && in_array($key($x), $names, true) && $this->isUnder($x, $country)));
            if ($hit) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * "Будва" made as a destination of its own (without a country): it goes under Црна Гора, so the menu shows
     * Црна Гора › Будва. An empty place of the same name made earlier by this tool is removed (no duplicates).
     */
    protected function adopt(Group $country, string $name): ?Group
    {
        $names = array_unique([$this->norm($name), $this->short($name)]);
        $top = $this->all->first(fn ($x) => $x->type === GroupType::Destination && ! $x->parent_id && $x->id !== $country->id
            && (in_array($this->norm($x->display_name), $names, true) || in_array($this->short($x->display_name), $names, true)));
        if (! $top) {
            return null;
        }
        $this->log[] = '↳ '.$top->display_name.' → '.__('under').' '.$country->display_name;
        foreach ($this->all->filter(fn ($x) => $x->type === GroupType::Place && $x->parent_id === $country->id
            && in_array($this->short($x->display_name), $names, true)) as $dup) {
            if (! $dup->placeAccommodations()->exists() && ! $dup->placeTours()->exists() && ! $this->all->contains('parent_id', $dup->id)) {
                $this->log[] = '− '.__('Place').': '.$country->display_name.' › '.$dup->display_name.' ('.__('duplicate, empty').')';
                if ($this->apply) {
                    $dup->delete();
                }
                $this->all = $this->all->reject(fn ($x) => $x->id === $dup->id)->values();
            }
        }
        if ($this->apply) {
            $top->parent_id = $country->id;
            $top->save();
        } else {
            $top->parent_id = $country->id;
        }

        return $top;
    }

    protected function isUnder(Group $x, Group $country): bool
    {
        $seen = [];
        for ($g = $x; $g && $g->parent_id && ! isset($seen[$g->id]); $g = $this->all->firstWhere('id', $g->parent_id)) {
            $seen[$g->id] = true;
            if ($g->parent_id === $country->id) {
                return true;
            }
        }

        return false;
    }

    protected function make(GroupType $type, string $name, ?Group $parent): Group
    {
        $this->log[] = '+ '.$type->getLabel().': '.($parent ? $parent->display_name.' › ' : '').$name;
        $g = new Group(['agency_id' => $this->agencyId, 'type' => $type->value, 'parent_id' => $parent?->id, 'is_active' => true,
            'sort_order' => $type === GroupType::Group ? 0 : ($this->all->where('type', $type)->max('sort_order') ?? 0) + 1]);
        $g->setTranslation('name', 'mk', $name);
        if ($this->apply) {
            $g->save();
        } else {
            $g->id = -1 - count($this->log);   // dry run: a placeholder id
        }
        $this->all->push($g);

        return $g;
    }
}
