<?php
declare(strict_types=1);

namespace SheepDropParty;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\entity\EntityDataHelper;
use pocketmine\entity\EntityFactory;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\plugin\PluginBase;
use pocketmine\world\World;
use SheepDropParty\entity\KrustyVillager;
use SheepDropParty\listener\KrustyProtectionListener;
use SheepDropParty\manager\DropPartyManager;

final class Main extends PluginBase{

    private DropPartyManager $dropPartyManager;

    protected function onEnable() : void{
        @mkdir($this->getDataFolder());
        $this->saveDefaultConfig();

        EntityFactory::getInstance()->register(
            KrustyVillager::class,
            static function(World $world, CompoundTag $nbt) : KrustyVillager{
                return new KrustyVillager(EntityDataHelper::parseLocation($nbt, $world));
            },
            ["minecraft:villager_v2", "KrustyVillager"]
        );

        $this->dropPartyManager = new DropPartyManager($this);
        $this->dropPartyManager->reloadFromConfig();
        $this->dropPartyManager->startAutoScheduler();

        $this->getServer()->getPluginManager()->registerEvents(new KrustyProtectionListener($this->dropPartyManager), $this);

        $this->getLogger()->info("SheepDropParty activé.");
    }

    protected function onDisable() : void{
        $this->dropPartyManager->forceStop(false);
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
        if(strtolower($command->getName()) !== "sheepdropparty"){
            return false;
        }

        $sub = strtolower($args[0] ?? "");
        switch($sub){
            case "start":
                if(!$this->dropPartyManager->startEvent()){
                    $sender->sendMessage($this->dropPartyManager->getMessage("already-running"));
                    return true;
                }
                $sender->sendMessage($this->dropPartyManager->getMessage("started-manual"));
                return true;

            case "stop":
                if(!$this->dropPartyManager->isRunning()){
                    $sender->sendMessage($this->dropPartyManager->getMessage("no-running"));
                    return true;
                }
                $this->dropPartyManager->forceStop(true);
                $sender->sendMessage($this->dropPartyManager->getMessage("stopped"));
                return true;

            case "reload":
                $this->dropPartyManager->reloadFromConfig();
                $this->dropPartyManager->startAutoScheduler();
                $sender->sendMessage($this->dropPartyManager->getMessage("reloaded"));
                return true;

            case "status":
                $sender->sendMessage($this->dropPartyManager->buildStatusMessage());
                return true;

            default:
                $sender->sendMessage($this->dropPartyManager->getMessage("usage"));
                return true;
        }
    }
}
