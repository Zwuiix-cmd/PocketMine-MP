<?php

declare(strict_types=1);

use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\WorldDataVersions;
use pocketmine\nbt\LittleEndianNbtSerializer;
use pocketmine\nbt\TreeRoot;
use pocketmine\utils\BinaryStream;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\format\io\leveldb\LevelDB;
use pocketmine\world\format\io\leveldb\SubChunkVersion;
use pocketmine\world\format\PalettedBlockArray;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $condition, string $message) : void{
	if(!$condition){
		throw new RuntimeException($message);
	}
}

$class = new ReflectionClass(LevelDB::class);
$provider = $class->newInstanceWithoutConstructor();
$serializer = GlobalBlockStateHandlers::getSerializer();
$class->getProperty('blockStateSerializer')->setValue($provider, $serializer);
$class->getProperty('blockStateDeserializer')->setValue($provider, GlobalBlockStateHandlers::getDeserializer());
$class->getProperty('blockDataUpgrader')->setValue($provider, GlobalBlockStateHandlers::getUpgrader());
$read = $class->getMethod('deserializeSubChunkData')->getClosure($provider);
$write = $class->getMethod('serializeBlockPalette')->getClosure($provider);
$readSize = $class->getProperty('blockStateReadCacheSize');
$writeCache = $class->getProperty('blockStateWriteCache');
$nbt = new LittleEndianNbtSerializer();
$logger = new class extends SimpleLogger{
	public array $errors = [];

	public function error($message) : void{
		$this->errors[] = $message;
	}
};

$stone = VanillaBlocks::STONE()->getStateId();
$dirt = VanillaBlocks::DIRT()->getStateId();
$prefix = str_repeat('x', 48);
$stoneTag = $serializer->serialize($stone)->toNbt();
$dirtTag = $serializer->serialize($dirt)->toNbt();
$stoneRoot = $nbt->write(new TreeRoot($stoneTag, $prefix));
$dirtRoot = $nbt->write(new TreeRoot($dirtTag, $prefix));
check(substr($stoneRoot, 0, 40) === substr($dirtRoot, 0, 40), 'Fixture must share the cache prefix');
$biomes = new PalettedBlockArray(1);
$readSubChunk = static function(string $palettes, int $layers = 1, int $chunkVersion = WorldDataVersions::CHUNK) use ($read, $biomes, $logger) : array{
	$header = chr($layers);
	if(WorldDataVersions::SUBCHUNK >= SubChunkVersion::PALETTED_MULTI_WITH_OFFSET){
		$header .= "\x00";
	}
	$stream = new BinaryStream($header . $palettes);
	$result = $read($stream, $chunkVersion, WorldDataVersions::SUBCHUNK, null, $biomes, $logger);
	check($stream->feof(), 'Palette bytes were not consumed');
	return array_map(static fn(PalettedBlockArray $layer) => $layer->getPalette(), $result->getBlockLayers());
};

check($readSubChunk("\x00" . $stoneRoot, 1, WorldDataVersions::CHUNK - 1) === [[$stone]], 'Older chunk did not decode');
check($readSize->getValue($provider) === 0, 'Older chunk populated the cache');
for($i = 0; $i < 2; ++$i){
	check($readSubChunk("\x00" . $dirtRoot . "\x00" . $stoneRoot, 2) === [[$dirt], [$stone]], 'Multilayer decode changed');
	check($readSize->getValue($provider) === 1, 'An earlier layer populated the cache');
}
check($readSubChunk("\x00" . $dirtRoot) === [[$dirt]], 'Prefix collision returned the wrong state');
check($readSize->getValue($provider) === 2, 'Colliding root was not cached');
try{
	$readSubChunk("\x00" . substr($stoneRoot, 0, -1));
	throw new RuntimeException('Truncated cached root was accepted');
}catch(CorruptedChunkException $e){
	check(str_contains($e->getMessage(), 'Invalid blockstate NBT at offset 0'), 'Corruption error changed');
}
$unknown = (clone $stoneTag)->setString('name', 'minecraft:unknown_cache_test_block');
for($i = 0; $i < 2; ++$i){
	$readSubChunk("\x00" . $nbt->write(new TreeRoot($unknown, $prefix)));
}
check(count($logger->errors) === 2 && $logger->errors[0] === $logger->errors[1], 'Unknown state diagnostics changed');
check($readSize->getValue($provider) === 2, 'Unknown state was cached');
$readSubChunk("\x00" . pack('V', 1) . $stoneRoot);
check($logger->errors[2] === 'Unexpected palette size for 0 bpb palette', 'Legacy palette warning changed');

for($i = 0; $i < 12; ++$i){
	$readSubChunk("\x00" . $nbt->write(new TreeRoot($stoneTag, substr($prefix, 0, -1) . chr($i))));
}
check($readSize->getValue($provider) === 8, 'Read cache prefix bucket exceeded its limit');
$readSubChunk("\x00" . $nbt->write(new TreeRoot($stoneTag, str_repeat('z', 1024))));
check($readSize->getValue($provider) === 8, 'Oversized root was cached');
for($i = 0; $i < 2050; ++$i){
	$readSubChunk("\x00" . $nbt->write(new TreeRoot($stoneTag, str_pad((string) $i, 48, 'y'))));
}
check($readSize->getValue($provider) === 2048, 'Read cache exceeded its limit');

$blocks = new PalettedBlockArray($stone);
$blocks->set(0, 0, 0, $dirt);
$expected = new BinaryStream();
$expected->putByte($blocks->getBitsPerBlock() << 1);
$expected->put($blocks->getWordArray());
$expected->putLInt(count($blocks->getPalette()));
$expected->put($nbt->writeMultiple(array_map(
	static fn(int $stateId) => new TreeRoot($serializer->serialize($stateId)->toNbt()),
	$blocks->getPalette()
)));
for($i = 0; $i < 2; ++$i){
	$stream = new BinaryStream();
	$write($stream, $blocks);
	check($stream->getBuffer() === $expected->getBuffer(), 'Serialized palette bytes changed');
	check(count($writeCache->getValue($provider)) === 2, 'Write cache should hold both states');
}
echo "LevelDB block state cache checks passed\n";

if(in_array('--bench', $argv, true)){
	$palette = "\x00" . $stoneRoot;
	$readCached = $class->getMethod('decodeBlockPalette')->getClosure($provider);
	$cases = [
		'Uncached read' => static fn() => $readCached(new BinaryStream($palette), $logger, false),
		'Cached read' => static fn() => $readCached(new BinaryStream($palette), $logger, true),
		'Uncached write palette' => static function() use ($nbt, $serializer, $blocks) : void{
			$stream = new BinaryStream();
			$stream->putByte($blocks->getBitsPerBlock() << 1);
			$stream->put($blocks->getWordArray());
			$stream->putLInt(count($blocks->getPalette()));
			$stream->put($nbt->writeMultiple(array_map(
				static fn(int $stateId) => new TreeRoot($serializer->serialize($stateId)->toNbt()),
				$blocks->getPalette()
			)));
		},
		'Cached write palette' => static fn() => $write(new BinaryStream(), $blocks),
	];
	foreach($cases as $label => $operation){
		$start = hrtime(true);
		for($i = 0; $i < 10000; ++$i){
			$operation();
		}
		printf("%s: %.2f µs/op\n", $label, (hrtime(true) - $start) / 10000000);
	}
}
