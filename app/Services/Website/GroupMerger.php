<?php

namespace App\Services\Website;

use App\Enums\GroupType;
use App\Models\Group;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Groups / destinations / places with the same name made more times (two "Црна Гора"): merged into one.
 * The one in use stays (active, with sub-items and offers); offers, sub-items and menu picks of the others move to it,
 * then the others are deleted. Places merge only within the same destination (Охрид in Macedonia ≠ elsewhere).
 */
class GroupMerger
{
    public array $log = [];

    protected Collection $all;

    public function __construct(protected int $agencyId, protected bool $apply = true) {}

    public function run(): array
    {
        $this->all = Group::withoutGlobalScopes()->where('agency_id', $this->agencyId)->get();
        $sets = $this->all->groupBy(fn (Group $g) => $g->type->value.'|'.$this->norm($g->display_name)
            .($g->type === GroupType::Place ? '|'.($g->destinationOfPlace()?->id ?? 0) : ''))->filter(fn ($s) => $s->count() > 1);
        foreach ($sets as $set) {
            // destinations under two different countries are not the same place
            $parents = $set->pluck('parent_id')->filter()->unique();
            if ($set->first()->type === GroupType::Destination && $parents->count() > 1) {
                continue;
            }
            $keep = $set->sortByDesc(fn ($g) => [(int) $g->is_active, $this->uses($g), -$g->id])->first();
            foreach ($set->reject(fn ($g) => $g->id === $keep->id) as $dup) {
                $this->merge($dup, $keep);
            }
        }
        if ($this->apply && $this->log) {
            WebsiteNotifier::metaChanged($this->agencyId);
        }

        return $this->log;
    }

    protected function merge(Group $dup, Group $keep): void
    {
        $this->log[] = '⇢ '.$keep->type->getLabel().' „'.$keep->display_name.'“: #'.$dup->id.' → #'.$keep->id;
        if (! $this->apply) {
            return;
        }
        DB::transaction(function () use ($dup, $keep) {
            foreach ($this->columns() as [$table, $col]) {
                DB::table($table)->where($col, $dup->id)->update([$col => $keep->id]);
            }
            // a sub-item must not become its own parent
            DB::table('groups')->where('id', $keep->id)->where('parent_id', $keep->id)->update(['parent_id' => $dup->parent_id !== $keep->id ? $dup->parent_id : null]);
            // the parent / image / description of the other one when this one has none
            $fill = [];
            foreach (['parent_id', 'image', 'external_url'] as $f) {
                if (! $keep->{$f} && $dup->{$f} && $dup->{$f} !== $keep->id) {
                    $fill[$f] = $dup->{$f};
                }
            }
            if (! $keep->is_active && $dup->is_active) {
                $fill['is_active'] = true;
            }
            $fill && Group::withoutGlobalScopes()->whereKey($keep->id)->update($fill);
            // lists of ids (apartments "also in groups", menu picks of the groups)
            foreach ([['accommodations', 'extra_group_ids'], ['groups', 'menu_destination_ids']] as [$table, $col]) {
                if (! Schema::hasColumn($table, $col)) {
                    continue;
                }
                DB::table($table)->whereNotNull($col)->where($col, 'like', '%'.$dup->id.'%')->orderBy('id')->each(function ($row) use ($table, $col, $dup, $keep) {
                    $ids = json_decode((string) $row->{$col}, true);
                    if (! is_array($ids) || ! in_array($dup->id, array_map('intval', $ids), true)) {
                        return;
                    }
                    $ids = array_values(array_unique(array_map(fn ($v) => (int) $v === $dup->id ? $keep->id : (int) $v, $ids)));
                    DB::table($table)->where('id', $row->id)->update([$col => json_encode($ids)]);
                });
            }
            Group::withoutGlobalScopes()->whereKey($dup->id)->first()?->delete();
        });
        // the offers that moved are sent to the website again
        foreach ([\App\Models\Accommodation::class, \App\Models\Tour::class, \App\Models\Event::class] as $m) {
            $q = $m::withoutGlobalScopes()->where(fn ($w) => $m === \App\Models\Event::class
                ? $w->where('destination_id', $keep->id)
                : $w->where('destination_id', $keep->id)->orWhere('group_id', $keep->id)->orWhere('place_id', $keep->id));
            $q->get()->each(fn ($r) => WebsiteNotifier::changed($r));
        }
    }

    /** every [table, column] pointing to groups */
    protected function columns(): array
    {
        $out = [];
        if (DB::getDriverName() === 'mysql') {
            foreach (DB::select('select TABLE_NAME t, COLUMN_NAME c from information_schema.KEY_COLUMN_USAGE where TABLE_SCHEMA = database() and REFERENCED_TABLE_NAME = ?', ['groups']) as $r) {
                $out[] = [$r->t, $r->c];
            }
        }
        foreach ([['groups', 'parent_id'], ['travel_objects', 'group_id'], ['travel_objects', 'destination_id'], ['tours', 'group_id'], ['tours', 'destination_id'], ['tours', 'place_id'],
            ['events', 'group_id'], ['events', 'destination_id'], ['accommodations', 'group_id'], ['accommodations', 'destination_id'], ['accommodations', 'place_id']] as $tc) {
            if (! in_array($tc, $out, true) && Schema::hasColumn($tc[0], $tc[1])) {
                $out[] = $tc;
            }
        }

        return $out;
    }

    protected function uses(Group $g): int
    {
        $n = $this->all->where('parent_id', $g->id)->count() * 10;
        foreach ([\App\Models\Accommodation::class, \App\Models\Tour::class] as $m) {
            $n += $m::withoutGlobalScopes()->where(fn ($q) => $q->where('destination_id', $g->id)->orWhere('place_id', $g->id)->orWhere('group_id', $g->id))->count();
        }

        return $n + \App\Models\Event::withoutGlobalScopes()->where('destination_id', $g->id)->count();
    }

    protected function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }
}
