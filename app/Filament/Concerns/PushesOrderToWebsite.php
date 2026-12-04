<?php

namespace App\Filament\Concerns;

/**
 * List pages whose rows can be dragged ("Reorder"): the new order goes to the website at once
 * (every list on the website follows "Order on the website").
 */
trait PushesOrderToWebsite
{
    public function reorderTable(array $order): void
    {
        parent::reorderTable($order);
        $model = static::getResource()::getModel();
        foreach ($model::query()->whereKey($order)->get() as $record) {
            \App\Services\Website\WebsiteNotifier::changed($record);
        }
    }
}
