<?php
declare(strict_types=1);

namespace SheepDropParty\listener;

use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\Listener;
use SheepDropParty\manager\DropPartyManager;

final class KrustyProtectionListener implements Listener{

    public function __construct(private DropPartyManager $manager){}

    public function onDamage(EntityDamageEvent $event) : void{
        if($this->manager->isKrusty($event->getEntity())){
            $event->cancel();
        }
    }

    public function onDamageByEntity(EntityDamageByEntityEvent $event) : void{
        if($this->manager->isKrusty($event->getDamager())){
            $event->cancel();
        }
    }
}
