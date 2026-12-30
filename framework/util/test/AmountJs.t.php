<?php
namespace util;

/**
 * Les montants que le navigateur calcule pendant la saisie, `round()`, `calculateExcludingFromIncluding()` et
 * `calculateVatFromIncluding()` de lime.js, contre ceux que le serveur écrit : `round()` de PHP et `AmountUi`.
 *
 * Avec `Math.round()`, 0,69 € TTC à 20 % montraient 0,12 € de TVA à la saisie quand la facture en portait 0,11 €. Les
 * fonctions tournent dans node, extraites de lime.js.
 *
 * Lancement : dev/test package=util file=AmountJs
 */
class AmountJsTest extends \Test {

	/**
	 * Une moitié s'éloigne de zéro, et se juge sur le nombre écrit : 1,005 vaut 1,00499… en flottant et s'arrondit à 1,01.
	 */
	public function testRoundLikeTheServer(): void {

		$pairs = [
			[1.005, 2], [-1.005, 2], [0.285, 2], [0.29, 2], [-0.29, 2], [2.675, 2], [1.5, 0], [-1.5, 0], [-2.5, 0], [0.5, 0], [-0.5, 0],
			[0.0, 2], [0.004, 2], [-0.004, 2], [1234567.895, 2], [0.12345, 4], [99999999.995, 2], [48390567609158456.0, 2], [-34390886660175736.0, 2],
		];

		mt_srand(20261222);

		for($i = 0; $i < 20000; $i++) {
			$pairs[] = [mt_rand(-10000000, 10000000) / 1000, mt_rand(0, 2)];
			$pairs[] = [mt_rand(-1000000, 1000000) / 7, mt_rand(0, 4)];
		}

		$rounded = $this->play('pairs.map(([value, places]) => round(value, places))', ['pairs' => $pairs]);

		if($this->assertEquals(count($pairs), count($rounded), 'node rend chaque valeur') === FALSE) {
			return;
		}

		$failures = [];

		foreach($pairs as $key => [$value, $places]) {

			if((float)$rounded[$key] !== round($value, $places)) {
				$failures[] = 'round('.$value.', '.$places.') : '.$rounded[$key].' à l\'écran, '.round($value, $places).' au serveur';
			}

		}

		$this->assertEquals([], array_slice($failures, 0, 5), count($failures).' valeurs s\'arrondissent autrement que sur le serveur');

	}

	/** Un champ vide vaut zéro, un texte reste « pas un nombre », et la précision absente est le centime. */
	public function testRoundOfAField(): void {

		$this->assertEquals([0, 12.35, 'number', TRUE, TRUE], $this->play('[round(""), round("12.345"), typeof round("48390567609158456"), Number.isNaN(round("abc")), Number.isNaN(round(undefined))]'), 'ce que rend un champ');

	}

	/** Les montants d'une ligne de caisse ou d'un justificatif, écrits à la main. */
	public function testExcludingRoundsFirst(): void {

		$cases = [
			[0.69, 20, 0.58, 0.11],
			[2.01, 20, 1.68, 0.33],
			[100.05, 20, 83.38, 16.67],
			[10.55, 5.5, 10, 0.55],
			[12, 0, 12, 0],
			[-2.01, 20, -1.68, -0.33],
			[10.555, 20, 8.8, 1.76],
			[1.005, 20, 0.84, 0.17],
		];

		$read = $this->play('cases.map(([amount, vatRate]) => [calculateExcludingFromIncluding(amount, vatRate), calculateVatFromIncluding(amount, vatRate)])', ['cases' => $cases]);

		foreach($cases as $key => [$including, $vatRate, $excluding, $vat]) {
			$this->assertEquals([$excluding, $vat], $read[$key] ?? NULL, $including.' € à '.$vatRate.' %, le HT puis la TVA');
		}

	}

	/** Le HT au centime, calculé ici en centimes entiers, et la TVA qui le complète, sur tous les montants de 0,01 € à 1 000 €. */
	public function testEveryCentMatchesDecimalArithmetic(): void {

		$read = $this->play('(() => {

			const failures = [];
			let count = 0;

			for(const vatRate of rates) {

				const divisor = 10000 + Math.round(vatRate * 100);

				for(let cents = 1; cents <= 100000; cents++) {

					const numerator = 2 * cents * 10000 + divisor;
					const excludingCents = (numerator - numerator % (2 * divisor)) / (2 * divisor);

					if(
						calculateExcludingFromIncluding(cents / 100, vatRate) !== excludingCents / 100 ||
						calculateVatFromIncluding(cents / 100, vatRate) !== (cents - excludingCents) / 100
					) {
						failures.push((cents / 100) +" € à "+ vatRate +" %");
					}

					count++;

				}

			}

			return {count, failed: failures.length, failures: failures.slice(0, 5)};

		})()', ['rates' => AmountTest::RATES]);

		$this->assertEquals(count(AmountTest::RATES) * 100000, $read['count'], 'chaque montant a été calculé');
		$this->assertEquals([], $read['failures'], $read['failed'].' montants s\'écartent du calcul décimal');

	}

	/** Une expression jouée sous les trois fonctions de lime.js, `$values` portant ses variables. */
	private function play(string $expression, array $values = []): array {

		$lime = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');
		$source = '';

		foreach(['round', 'calculateExcludingFromIncluding', 'calculateVatFromIncluding'] as $name) {

			if($this->assertTrue(preg_match('/\nfunction '.$name.'\(.*?\n}\n/s', $lime, $match) === 1, 'lime.js déclare '.$name.'()') === FALSE) {
				return [];
			}

			$source .= $match[0];

		}

		foreach($values as $name => $value) {
			$source .= 'const '.$name.' = '.json_encode($value).';';
		}

		return $this->evalNode($source.'process.stdout.write(JSON.stringify('.$expression.'));') ?? [];

	}

}
?>
