<?php
namespace proof;

/**
 * La réduction d'une photo dans le navigateur, avant son dépôt (`MainDrop.reduce()`, main/main/static/js/drop.js),
 * avec les réglages que le produit pose sur la zone de dépôt (`ProofUi::getSendAttributes()`) :
 * - les tailles rendues sont celles du serveur, les mêmes que dans `ReducePhoto.t.php` ;
 * - une image allongée trop lourde est réduite jusqu'à tenir sous le poids stocké, et pas davantage ;
 * - une photo que le navigateur ne sait pas redessiner part telle quelle.
 *
 * Le script tourne dans node. L'image et le canevas y sont des doublures, qui n'ont que des dimensions : un fichier
 * rendu y pèse ses pixels, au poids par pixel que le cas donne à son format. Le rendu lui-même s'éprouve dans Chrome.
 *
 * Lancement : dev/test package=proof file=ReduceDeposit
 */
class ReduceDepositTest extends \Test {

	/** Le poids d'un pixel, en octets : léger, rien ne dépasse la borne. */
	const LIGHT = ['image/jpeg' => 0.1, 'image/png' => 0.1];

	public function testTheBrowserGivesTheSameSizesAsTheServer(): void {

		$cases = [];
		$expected = [];

		foreach(ReducePhotoTest::LONG_KEPT as [$width, $height]) {
			$cases[] = [$width, $height, 'image/png', 1000, self::LIGHT];
			$expected[] = ['capture.png', 'image/png', TRUE, NULL];
		}

		foreach(ReducePhotoTest::REDUCED as [$width, $height, $size]) {
			$cases[] = [$width, $height, 'image/png', 1000, self::LIGHT];
			$expected[] = ['capture.png', 'image/png', FALSE, $size];
		}

		foreach($this->play($cases) as $position => $result) {
			$this->assertEquals($expected[$position], array_slice($result, 0, 4), 'une image de '.$cases[$position][0].' x '.$cases[$position][1]);
		}

	}

	public function testALongImageTooHeavyIsReducedUntilItFits(): void {

		$heavy = ProofSetting::MAX_SIZE + 1;

		$cases = [
			'un JPEG au petit côté déjà juste' => [1400, 16000, 'image/jpeg', $heavy, ['image/jpeg' => 0.4]],
			'un PNG léger, trop lourd une fois réduit' => [2000, 16000, 'image/png', 1000, ['image/png' => 1, 'image/jpeg' => 0.4]],
			'un PNG lourd' => [1400, 16000, 'image/png', $heavy, ['image/png' => 1, 'image/jpeg' => 0.4]],
		];

		foreach(array_combine(array_keys($cases), $this->play(array_values($cases))) as $what => [$name, $type, $isKept, $size, $weight]) {

			$this->assertEquals([($cases[$what][2] === 'image/png') ? 'capture.jpg' : 'capture.png', 'image/jpeg', FALSE], [$name, $type, $isKept], $what.' : rendu en JPEG');
			$this->assertTrue($weight <= ProofSetting::MAX_SIZE, $what.' : il tient sous la borne : '.$weight.' octets');
			$this->assertTrue($weight > 0.8 * ProofSetting::MAX_SIZE, $what.' : sans perdre plus que nécessaire : '.implode(' x ', $size));

		}

	}

	public function testAnOrdinaryPhotoIsNeverReducedFurther(): void {

		[$photo, $small, $png] = $this->play([
			[3000, 4000, 'image/jpeg', ProofSetting::MAX_SIZE + 1, ['image/jpeg' => 2]],
			[2000, 2500, 'image/jpeg', ProofSetting::MAX_SIZE + 1, ['image/jpeg' => 2]],
			[3000, 4000, 'image/png', 1000, ['image/png' => 2, 'image/jpeg' => 0.4]],
		]);

		$this->assertEquals([1875, 2500], $photo[3], 'une photo reste à sa taille de lecture, même trop lourde : le serveur la refuse');
		$this->assertTrue($small[2], 'et part telle quelle quand elle y est déjà');
		$this->assertEquals(['capture.jpg', 'image/jpeg', FALSE, [1875, 2500]], array_slice($png, 0, 4), 'un PNG léger, trop lourd une fois réduit, passe en JPEG à la même taille, comme sur le serveur');

	}

	public function testAPhotoTheBrowserCannotDrawIsKept(): void {

		foreach($this->play([
			[2000, 16000, 'image/jpeg', 1000, ['image/jpeg' => NULL]],
			[2000, 16000, 'image/png', 1000, ['image/jpeg' => NULL, 'image/png' => NULL]],
			[NULL, NULL, 'image/jpeg', 1000, self::LIGHT],
		]) as $position => $result) {
			$this->assertTrue($result[2], 'cas '.$position.' : le fichier choisi part tel quel');
		}

	}

	/**
	 * @param array $cases [largeur, hauteur, type, poids du fichier, poids d'un pixel par type rendu] ; une largeur NULL ne s'ouvre pas, un poids NULL ne se rend pas
	 * @return array [nom, type, si c'est le fichier choisi, dimensions rendues, poids]
	 */
	private function play(array $cases): array {

		$attributes = new class() extends ProofUi {

			public function read(): string {
				return $this->getSendAttributes();
			}

		};

		preg_match_all('/data-(photo-\w+)="(\d+)"/', $attributes->read(), $matches, PREG_SET_ORDER);

		$settings = [];

		foreach($matches as [, $name, $value]) {
			$settings[lcfirst(str_replace('-', '', ucwords($name, '-')))] = $value;
		}

		return $this->evalNode('
			const source = require("fs").readFileSync('.json_encode(LIME_DIRECTORY.'/main/main/static/js/drop.js').', "utf8");

			let current;

			const createImageBitmap = async () => {
				if(current[0] === null) {
					throw new Error("unreadable");
				}
				return {width: current[0], height: current[1], close: () => {}};
			};

			const document = {
				delegateEventListener: () => {},
				createElement: () => ({
					getContext: () => ({drawImage: () => {}, fillRect: () => {}}),
					toBlob: function(resolve, type) {
						const weight = current[4][type];
						resolve(weight === null ? null : {width: this.width, height: this.height, size: Math.round(this.width * this.height * weight)});
					}
				})
			};

			class File {
				constructor([blob], name, {type}) {
					Object.assign(this, {name, type, size: blob.size, dimensions: [blob.width, blob.height]});
				}
			}

			const MainDrop = new Function("createImageBitmap", "document", "File", source + "; return MainDrop;")(createImageBitmap, document, File);

			(async () => {

				const results = [];

				for(const item of '.json_encode($cases).') {
					current = item;
					const file = {name: "capture.png", type: item[2], size: item[3]};
					const reduced = await MainDrop.reduce('.json_encode($settings).', file);
					results.push([reduced.name, reduced.type, reduced === file, reduced.dimensions ?? null, reduced.size]);
				}

				process.stdout.write(JSON.stringify(results));

			})();
		') ?? [];

	}

}
?>
