<?php
declare(strict_types=1);

namespace SheepDropParty\manager;

use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\item\StringToItemParser;
use pocketmine\scheduler\ClosureTask;
use pocketmine\scheduler\TaskHandler;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use pocketmine\world\Position;
use pocketmine\world\World;
use SheepDropParty\entity\KrustyVillager;
use SheepDropParty\Main;

final class DropPartyManager{

    private const PHASE_IDLE = 0;
    private const PHASE_FIND = 1;
    private const PHASE_REWARD = 2;

    private array $messages = [];
    private array $warzone = [];
    private array $eventSettings = [];
    private array $rewardDrops = [];

    private ?Entity $villager = null;
    private int $phase = self::PHASE_IDLE;
    private int $remainingSeconds = 0;

    private int $findPhaseSeconds = 60;
    private int $rewardPhaseSeconds = 120;
    private int $rewardIntervalSeconds = 3;
    private int $rewardPopupRadius = 30;
    private int $autoIntervalSeconds = -1;
    private float $villagerScale = 1.2;

    private ?TaskHandler $autoTask = null;
    private ?TaskHandler $tickTask = null;

    public function __construct(private Main $plugin){}

    public function reloadFromConfig() : void{
        $this->plugin->reloadConfig();
        $cfg = $this->plugin->getConfig();

        $this->messages = (array)$cfg->get("messages", []);
        $this->warzone = (array)$cfg->get("warzone", []);
        $this->eventSettings = (array)$cfg->get("event", []);
        $this->rewardDrops = (array)((array)$cfg->get("rewards", []))["drops"] ?? [];

        $this->findPhaseSeconds = max(1, (int)($this->eventSettings["find-phase-seconds"] ?? 60));
        $this->rewardPhaseSeconds = max(1, (int)($this->eventSettings["reward-phase-seconds"] ?? 120));
        $this->rewardIntervalSeconds = max(1, (int)($this->eventSettings["reward-interval-seconds"] ?? 3));
        $this->rewardPopupRadius = max(1, (int)($this->eventSettings["reward-popup-radius"] ?? 30));
        $this->autoIntervalSeconds = (int)($this->eventSettings["auto-start-interval-seconds"] ?? -1);
        $this->villagerScale = max(0.1, (float)($this->eventSettings["villager-scale"] ?? 1.2));
    }

    public function startAutoScheduler() : void{
        $this->autoTask?->cancel();
        if($this->autoIntervalSeconds <= 0){
            return;
        }

        $this->autoTask = $this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
            if($this->isRunning() || !(bool)$this->plugin->getConfig()->get("enabled", true)){
                return;
            }
            $this->startEvent();
        }), $this->autoIntervalSeconds * 20);
    }

    public function startEvent() : bool{
        if($this->isRunning()){
            return false;
        }

        $spawn = $this->findRandomPosition();
        if($spawn === null){
            return false;
        }

        $this->villager = new KrustyVillager(Location::fromObject($spawn->add(0.5, 0, 0.5), $spawn->getWorld()));
        $this->villager->setScale($this->villagerScale);
        $this->updateNametag();
        $this->villager->setNameTagAlwaysVisible();
        $this->villager->setNameTagVisible();
        $this->villager->spawnToAll();

        $this->phase = self::PHASE_FIND;
        $this->remainingSeconds = $this->findPhaseSeconds;

        $this->broadcastLines("start-broadcast", [
            "{world}" => $spawn->getWorld()->getFolderName(),
            "{x}" => (string)$spawn->getFloorX(),
            "{y}" => (string)$spawn->getFloorY(),
            "{z}" => (string)$spawn->getFloorZ(),
            "{findTime}" => (string)$this->findPhaseSeconds
        ]);

        $this->startTickLoop();
        return true;
    }

    private function startTickLoop() : void{
        $this->tickTask?->cancel();
        $this->tickTask = $this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
            if(!$this->isRunning()){
                return;
            }

            $this->remainingSeconds--;
            $this->updateNametag();

            if($this->phase === self::PHASE_FIND){
                if($this->remainingSeconds <= 0){
                    $this->startRewardPhase();
                }
                return;
            }

            if($this->phase === self::PHASE_REWARD){
                $elapsed = $this->rewardPhaseSeconds - $this->remainingSeconds;
                if($elapsed >= 0 && ($elapsed % $this->rewardIntervalSeconds) === 0){
                    $this->doRewardPulse();
                }
                if($this->remainingSeconds <= 0){
                    $this->finishEvent();
                }
            }
        }), 20);
    }

    private function startRewardPhase() : void{
        if($this->phase !== self::PHASE_FIND){
            return;
        }
        $this->phase = self::PHASE_REWARD;
        $this->remainingSeconds = $this->rewardPhaseSeconds;
        $this->updateNametag();

        $this->broadcastLines("reward-phase-start", [
            "{rewardTime}" => (string)$this->rewardPhaseSeconds,
            "{interval}" => (string)$this->rewardIntervalSeconds
        ]);
    }

    private function doRewardPulse() : void{
        if($this->villager === null || $this->villager->isClosed()){
            return;
        }

        $this->applyRandomLook();
        $this->dropConfiguredItems();
        $this->sendRewardPopupNearby();
    }

    private function applyRandomLook() : void{
        if($this->villager === null || $this->villager->isClosed()){
            return;
        }

        $cfg = (array)($this->eventSettings["random-look"] ?? []);
        if(!(bool)($cfg["enabled"] ?? true)){
            return;
        }

        $minYaw = (float)($cfg["min-yaw"] ?? 0);
        $maxYaw = (float)($cfg["max-yaw"] ?? 360);
        $minPitch = (float)($cfg["min-pitch"] ?? -20);
        $maxPitch = (float)($cfg["max-pitch"] ?? 20);

        if($minYaw > $maxYaw){ [$minYaw, $maxYaw] = [$maxYaw, $minYaw]; }
        if($minPitch > $maxPitch){ [$minPitch, $maxPitch] = [$maxPitch, $minPitch]; }

        $yaw = mt_rand((int)round($minYaw * 10), (int)round($maxYaw * 10)) / 10;
        $pitch = mt_rand((int)round($minPitch * 10), (int)round($maxPitch * 10)) / 10;

        $pos = $this->villager->getPosition();
        $this->villager->teleport(new Location($pos->x, $pos->y, $pos->z, $pos->getWorld(), $yaw, $pitch));
    }

    public function finishEvent() : void{
        if(!$this->isRunning()){
            return;
        }

        $this->tickTask?->cancel();
        $this->tickTask = null;

        if($this->villager !== null && !$this->villager->isClosed()){
            $this->villager->flagForDespawn();
        }
        $this->villager = null;

        $this->phase = self::PHASE_IDLE;
        $this->remainingSeconds = 0;

        $this->broadcastLines("end-broadcast");
    }

    public function forceStop(bool $announce) : void{
        if($announce){
            $this->broadcastMessage("stopped");
        }
        $this->finishEvent();
    }

    public function isRunning() : bool{
        return $this->phase !== self::PHASE_IDLE;
    }

    public function isKrusty(Entity $entity) : bool{
        return $this->villager !== null && !$this->villager->isClosed() && $entity->getId() === $this->villager->getId();
    }

    public function buildStatusMessage() : string{
        if(!$this->isRunning()){
            return $this->getMessage("status-idle");
        }

        if($this->phase === self::PHASE_FIND){
            return $this->getMessage("status-running-find", ["{time}" => (string)$this->remainingSeconds]);
        }

        return $this->getMessage("status-running-reward", [
            "{time}" => (string)$this->remainingSeconds,
            "{interval}" => (string)$this->rewardIntervalSeconds
        ]);
    }

    public function getMessage(string $key, array $replace = []) : string{
        return TextFormat::colorize((string)($this->messages["prefix"] ?? "") . strtr((string)($this->messages[$key] ?? $key), $replace));
    }

    private function broadcastMessage(string $key, array $replace = []) : void{
        Server::getInstance()->broadcastMessage($this->getMessage($key, $replace));
    }

    private function broadcastLines(string $key, array $replace = []) : void{
        $prefix = (string)($this->messages["prefix"] ?? "");
        foreach((array)($this->messages[$key] ?? []) as $line){
            Server::getInstance()->broadcastMessage(TextFormat::colorize($prefix . strtr((string)$line, $replace)));
        }
    }

    private function dropConfiguredItems() : void{
        if($this->villager === null || $this->villager->isClosed()){
            return;
        }

        if(count($this->rewardDrops) === 0){
            return;
        }

        $world = $this->villager->getWorld();
        $origin = $this->villager->getPosition();

        foreach($this->rewardDrops as $drop){
            $itemName = strtolower((string)($drop["item"] ?? ""));
            if($itemName === ""){
                continue;
            }

            $chance = max(0, min(100, (int)($drop["chance"] ?? 100)));
            if(mt_rand(1, 100) > $chance){
                continue;
            }

            $min = max(1, (int)($drop["min"] ?? 1));
            $max = max($min, (int)($drop["max"] ?? $min));
            $amount = mt_rand($min, $max);

            $item = StringToItemParser::getInstance()->parse($itemName);
            if($item === null){
                continue;
            }

            $item->setCount($amount);
            $world->dropItem($origin, $item);
        }
    }

    private function sendRewardPopupNearby() : void{
        if($this->villager === null || $this->villager->isClosed()){
            return;
        }

        $center = $this->villager->getPosition();
        $maxDistanceSquared = $this->rewardPopupRadius * $this->rewardPopupRadius;
        $message = $this->getMessage("reward-drop");

        foreach(Server::getInstance()->getOnlinePlayers() as $player){
            if($player->getWorld()->getFolderName() !== $center->getWorld()->getFolderName()){
                continue;
            }
            if($player->getPosition()->distanceSquared($center) > $maxDistanceSquared){
                continue;
            }
            $player->sendPopup($message);
        }
    }

    private function updateNametag() : void{
        if($this->villager === null || $this->villager->isClosed()){
            return;
        }

        $phaseLine = match($this->phase){
            self::PHASE_FIND => "§eÉtape: §fRecherche des joueurs",
            self::PHASE_REWARD => "§eÉtape: §aDistribution des récompenses",
            default => "§eÉtape: §7En pause"
        };

        $timerLine = "§fTemps restant: §d" . max(0, $this->remainingSeconds) . "s";
        $this->villager->setNameTag("§d🤡 §fKrusty le clown\n" . $phaseLine . "\n" . $timerLine);
    }

    private function findRandomPosition() : ?Position{
        $worldName = (string)($this->warzone["world"] ?? "world");
        $wm = $this->plugin->getServer()->getWorldManager();
        if(!$wm->isWorldLoaded($worldName)){
            $wm->loadWorld($worldName);
        }

        $world = $wm->getWorldByName($worldName);
        if(!$world instanceof World){
            return null;
        }

        $minX = (int)($this->warzone["min-x"] ?? -100);
        $maxX = (int)($this->warzone["max-x"] ?? 100);
        $minY = (int)($this->warzone["min-y"] ?? 65);
        $maxY = (int)($this->warzone["max-y"] ?? 90);
        $minZ = (int)($this->warzone["min-z"] ?? -100);
        $maxZ = (int)($this->warzone["max-z"] ?? 100);

        if($minX > $maxX || $minY > $maxY || $minZ > $maxZ){
            return null;
        }

        $x = mt_rand($minX, $maxX);
        $z = mt_rand($minZ, $maxZ);
        $highestY = $world->getHighestBlockAt($x, $z);
        $y = max($minY, min($maxY, $highestY + 1));

        return new Position($x, $y, $z, $world);
    }
}
