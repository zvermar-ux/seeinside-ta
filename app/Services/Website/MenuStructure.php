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
                    $ids[] = ($this->findUnder($d, $r) ?? $this->make(GroupType::Place, $r, $d))->id;
                }
            }
            $ids = array_values(array_unique(array_filter($ids)));
            $old = array_map('intval', (array) ($group->menu_destination_ids ?? []));
            // the chosen ones first in the plan order; what was added by hand stays after them
            $merged = array_values(array_unique(array_merge($ids, $old)));
            if ($merged !== $old) {
                $this->log[] = '✓ '.$group->display_name.': '.count($ids).' '.__('destinations / places in the menu');
                if ($this->apply && $group->exists) {
                    $group->menu_destination_ids = $merged;
                    $group->save();
                }
            }
        }

        return $this->log;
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
        return $this->all->first(fn ($x) => $x->type === $type && $this->norm($x->display_name) === $this->norm($name));
    }

    /** a destination / place with this name (or its short name) under the country */
    protected function findUnder(Group $country, string $name): ?Group
    {
        $names = array_unique([$this->norm($name), $this->short($name)]);
        foreach ([fn ($x) => $this->norm($x->display_name), fn ($x) => $this->short($x->display_name)] as $key) {
            $hit = $this->all->first(fn ($x) => $x->id !== $country->id && in_array($x->type, [GroupType::Destination, GroupType::Place], true)
                && in_array($key($x), $names, true) && $this->isUnder($x, $country));
            if ($hit) {
                return $hit;
            }
        }

        return null;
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
