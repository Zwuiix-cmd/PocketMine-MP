<?php

declare(strict_types=1);

use pocketmine\world\format\Chunk;
use pocketmine\world\format\LightArray;
use pocketmine\world\light\LightPopulationTask;
use pocketmine\world\World;

require dirname(__DIR__) . "/vendor/autoload.php";

$chunk = new Chunk([], true);
$result = null;
$chunkTask = new LightPopulationTask($chunk, static function(array $block, array $sky, array $height) use (&$result) : void{
	$result = [$block, $sky, $height];
});
$chunkTask->onRun();
$chunkTask->onCompletion();
[$block, $sky, $height] = $result;
$keys = range(Chunk::MIN_SUBCHUNK_INDEX, Chunk::MAX_SUBCHUNK_INDEX);
if(array_keys($block) !== $keys || array_keys($sky) !== $keys || count($height) !== Chunk::EDGE_LENGTH ** 2){
	throw new RuntimeException("Unexpected empty chunk result shape");
}
foreach($keys as $y){
	if(!$block[$y]->isUniform(0) || !$sky[$y]->isUniform(15)){
		throw new RuntimeException("Unexpected empty chunk light at Y=$y");
	}
}
$block[$keys[0]]->set(0, 0, 0, 1);
if(!$block[$keys[1]]->isUniform(0)){
	throw new RuntimeException("Decoded arrays share mutable state");
}

$encode = new ReflectionMethod(LightPopulationTask::class, "encodeLightArray");
$decode = new ReflectionMethod(LightPopulationTask::class, "decodeLightArrays");
$fixtures = [
	[LightArray::fill(0), "\x00"],
	[LightArray::fill(15), "\x0f"],
	[LightArray::fill(7), "\xff" . str_repeat("\x77", 2048)],
	[new LightArray(str_repeat("\xff", 2047) . "\x0f"), "\xff" . str_repeat("\xff", 2047) . "\x0f"],
];
$payload = "";
$expected = [];
foreach($keys as $index => $y){
	[$light, $encoded] = $fixtures[$index % count($fixtures)];
	$actual = $encode->invoke(null, $light);
	if($actual !== $encoded){
		throw new RuntimeException("Unexpected light encoding at Y=$y");
	}
	$payload .= $actual;
	$expected[$y] = $light->getData();
}
if(array_map(static fn(LightArray $light) : string => $light->getData(), $decode->invoke(null, $payload)) !== $expected){
	throw new RuntimeException("Mixed light arrays failed round-trip");
}

$heights = array_fill(0, Chunk::EDGE_LENGTH ** 2, 0);
$heights[0] = World::Y_MIN;
$heights[1] = World::Y_MAX;
$heightProperty = new ReflectionProperty(LightPopulationTask::class, "resultHeightMap");
$heightProperty->setValue($chunkTask, pack("s*", ...$heights));
$chunkTask->onCompletion();
if($result[2] !== $heights){
	throw new RuntimeException("Signed heights failed round-trip");
}
echo "LightPopulationTask round-trip OK\n";
