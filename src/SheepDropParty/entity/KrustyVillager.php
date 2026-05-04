<?php
declare(strict_types=1);

namespace SheepDropParty\entity;

use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;

final class KrustyVillager extends Living{

    public static function getNetworkTypeId() : string{
        return "minecraft:villager_v2";
    }

    protected function getInitialSizeInfo() : EntitySizeInfo{
        return new EntitySizeInfo(1.95, 0.6);
    }

    public function getName() : string{
        return "KrustyLeClown";
    }

    public function getPickedItem() : ?Item{
        return VanillaItems::EMERALD();
    }
}
