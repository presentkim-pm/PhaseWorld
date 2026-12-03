<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\world\InstanceWorldData;
use kim\present\phaseworld\world\PhaseWorldProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\math\Vector3;
use pocketmine\world\format\io\data\BedrockWorldData;
use pocketmine\world\WorldCreationOptions;

final class InstanceWorldDataTest extends TestCase{

    private string $dir;

    protected function setUp() : void{
        $this->dir = sys_get_temp_dir() . "/phaseworld-instance-data-" . bin2hex(random_bytes(6));
        mkdir($this->dir);
        BedrockWorldData::generate($this->dir, "template", new WorldCreationOptions());
    }

    protected function tearDown() : void{
        foreach(glob($this->dir . "/*") ?: [] as $file){
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function createInstanceData() : InstanceWorldData{
        return new InstanceWorldData(PhaseWorldProvider::cloneWorldData(new BedrockWorldData($this->dir . "/level.dat")));
    }

    public function testSaveNeverWritesTheTemplateLevelDat() : void{
        $path = $this->dir . "/level.dat";
        $before = file_get_contents($path);

        $data = $this->createInstanceData();
        $data->setName("template#0123456789ab");
        $data->setTime(1234);
        $data->setSpawn(new Vector3(7, 8, 9));
        $data->save();

        self::assertSame($before, file_get_contents($path));
        self::assertSame("template", (new BedrockWorldData($path))->getName());
    }

    public function testChangesStayInTheInstanceData() : void{
        $data = $this->createInstanceData();
        $data->setName("template#0123456789ab");
        $data->setTime(1234);
        $data->setSpawn(new Vector3(7, 8, 9));
        $data->setRainLevel(0.5);

        self::assertSame("template#0123456789ab", $data->getName());
        self::assertSame(1234, $data->getTime());
        self::assertSame(7, $data->getSpawn()->getFloorX());
        self::assertSame(0.5, $data->getRainLevel());
    }
}
