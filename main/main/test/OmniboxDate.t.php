<?php
namespace main;

require_once __DIR__.'/OmniboxFixture.php';

/**
 * Une date tapée dans une recherche (`OmniboxUi::getFromSearch()`, clé `date` d'un champ) : ce que le navigateur en lit
 * (`UtilOmnibox.readDate()`), la ligne qu'il propose et le jeton que le serveur écrit pour la même date.
 *
 * Lancement : dev/test package=main file=OmniboxDate
 */
class OmniboxDateTest extends \Test {

	use OmniboxFixture;

	private const string URL = '/liste';

	private function getFields(): array {

		return [
			['name' => 'from', 'group' => 'Période', 'date' => 'Depuis le {value}', 'values' => ['2026-12-18' => '7 derniers jours']],
			['name' => 'name', 'group' => 'Nom', 'text' => 'Nom contenant {value}'],
			['name' => 'to', 'group' => 'Période', 'date' => 'Jusqu\'au {value}'],
		];

	}

	/** @return array[] Ce que chaque texte propose et ce qu'Entrée prend, un jour donné. */
	private function type(array $texts, string $today): array {

		$this->setClock($today.' 10:00:00');

		return $this->typeOmnibox(OmniboxUi::getFromSearch(new \Search([]), $this->getFields(), self::URL, folded: FALSE), $texts);

	}

	/** @param string[] $dates Le jour que chaque texte désigne, ou NULL quand il reste du texte. */
	private function assertDates(array $dates, string $today): void {

		$results = $this->type(array_map(strval(...), array_keys($dates)), $today);

		$this->assertEquals(count($dates), count($results), 'chaque texte est tapé');

		foreach(array_keys($dates) as $position => $text) {

			$date = $dates[$text];
			$taken = $results[$position]['taken'] ?? NULL;

			if($date === NULL) {
				$this->assertEquals(['Nom contenant '.$text], array_keys($results[$position]['lines'] ?? []), '« '.$text.' » n\'est pas une date, seule la ligne du nom se propose');
			} else {
				$this->assertEquals(self::URL.'?from='.$date, $taken, '« '.$text.' » tapé le '.$today.' mène au '.$date);
			}

		}

	}

	public function testWrittenForms(): void {

		$this->assertDates([
			'12/12/2026' => '2026-12-12',
			'12/12/26' => '2026-12-12',
			'12.12.2026' => '2026-12-12',
			'2026-03-01' => '2026-03-01',
			'12 décembre 2026' => '2026-12-12',
			'12 DECEMBRE 2026' => '2026-12-12',
			'1er déc. 2026' => '2026-12-01',
			'1/3/2025' => '2025-03-01',
			' 12/12/2026 ' => '2026-12-12',
		], '2026-12-24');

	}

	public function testWithoutYearIsTheLastPast(): void {

		$this->assertDates(['12/12' => '2026-12-12', '12.12' => '2026-12-12', '12 décembre' => '2026-12-12', '24/12' => '2026-12-24', '25/12' => '2025-12-25'], '2026-12-24');
		$this->assertDates(['12/12' => '2025-12-12', '05/03' => '2026-03-05', '6 mars' => '2025-03-06'], '2026-03-05');

	}

	public function testLeapDay(): void {

		$this->assertDates(['29/02' => '2024-02-29', '29/02/2024' => '2024-02-29', '29/02/2026' => NULL], '2026-12-24');
		$this->assertDates(['29 février' => '2028-02-29'], '2028-02-29');
		$this->assertDates(['29 février' => '2024-02-29'], '2028-02-28');

	}

	public function testNotADate(): void {

		$this->assertDates([
			'31/02' => NULL,
			'31/02/2026' => NULL,
			'32/12/2026' => NULL,
			'12/13' => NULL,
			'0/12' => NULL,
			'12/0' => NULL,
			'12/12.2026' => NULL,
			'12/12/202' => NULL,
			'2026-13-01' => NULL,
			'12' => NULL,
			'12er décembre' => NULL,
			'12 dupont' => NULL,
		], '2026-12-24');

	}

	/** Deux lettres ne disent pas un mois, « jui » en désigne deux : la personne n'a pas fini d'écrire. */
	public function testMonthBeginning(): void {

		$this->assertDates(['12 ja' => NULL, '12 jui' => NULL, '12 juil' => '2026-07-12', '12 mar' => '2026-03-12', '12 mai' => '2026-05-12', '12 aou' => '2026-08-12'], '2026-12-24');

	}

	/** La ligne se lit avant Entrée, le jeton après : les deux disent le même jour dans les mêmes mots. */
	public function testLineReadsAsItsToken(): void {

		$dates = [];

		for($month = 1; $month <= 12; $month++) {
			$dates['1/'.$month.'/2025'] = sprintf('2025-%02d-01', $month);
			$dates['22/'.$month.'/2025'] = sprintf('2025-%02d-22', $month);
		}

		$results = $this->type(array_keys($dates), '2026-12-24');

		foreach(array_values($dates) as $position => $date) {

			$tokens = OmniboxUi::getSearchTokens(new \Search(['from' => $date]), $this->getFields(), self::URL);

			$this->assertEquals($tokens[0]['label'], $results[$position]['marked'] ?? NULL, 'la ligne et le jeton du '.$date);

		}

		$this->assertEquals('Depuis le 1er août 2025', $results[14]['marked'] ?? NULL, 'le premier du mois, mois accentué');
		$this->assertEquals('Depuis le 22 décembre 2025', $results[23]['marked'] ?? NULL, 'un autre jour');

	}

	/** Les deux bornes viennent avant le nom, qui reste proposé : « 12/12 » peut être dans un nom. */
	public function testDatesComeBeforeTheText(): void {

		$results = $this->type(['12/12', '7 derniers'], '2026-12-24');

		$this->assertEquals([
			'Depuis le 12 décembre 2026' => self::URL.'?from=2026-12-12',
			'Jusqu\'au 12 décembre 2026' => self::URL.'?to=2026-12-12',
			'Nom contenant 12/12' => self::URL.'?name=12%2F12',
		], $results[0]['lines'] ?? NULL, 'les lignes d\'une date, dans l\'ordre des champs, puis celle du nom');

		$this->assertEquals(self::URL.'?from=2026-12-18', $results[1]['lines']['7 derniers jours'] ?? NULL, 'un jour proposé d\'avance se cherche par son nom');

	}

	/** L'autre borne posée reste dans l'adresse. */
	public function testBothBounds(): void {

		$this->setClock('2026-12-24 10:00:00');

		$html = OmniboxUi::getFromSearch(new \Search(['from' => '2026-12-01']), $this->getFields(), self::URL, folded: FALSE);

		$results = $this->typeOmnibox($html, ['12/12']);

		$this->assertEquals(self::URL.'?from=2026-12-01&to=2026-12-12', $results[0]['lines']['Jusqu\'au 12 décembre 2026'] ?? NULL, 'la fin garde le début');
		$this->assertEquals(self::URL.'?from=2026-12-12', $results[0]['lines']['Depuis le 12 décembre 2026'] ?? NULL, 'le début remplace le début');

	}

	public function testToken(): void {

		$label = fn(string $value) => OmniboxUi::getSearchTokens(new \Search(['from' => $value]), $this->getFields(), self::URL)[0]['label'];

		$this->assertEquals('Depuis le 12 décembre 2026', $label('2026-12-12'), 'une date de l\'adresse se lit en toutes lettres');
		$this->assertEquals('7 derniers jours', $label('2026-12-18'), 'un jour proposé d\'avance garde son nom');
		$this->assertEquals('Période 2026-02-31', $label('2026-02-31'), 'ce qui n\'est pas une date reste tel quel, à retirer par sa croix');

	}

	/** Le navigateur lit la date et compare les libellés : une route répondrait sans eux, et rien ne le dirait. */
	public function testRefusedWithARoute(): void {

		foreach(['date' => ['date' => 'Depuis le {value}'], 'exact' => ['values' => ['paid' => 'Payé'], 'exact' => TRUE]] as $key => $field) {

			try {
				OmniboxUi::getFromSearch(new \Search([]), [['name' => 'criterion', 'group' => 'Critère'] + $field], self::URL, suggestionsUrl: '/liste:query');
				$this->assertFail('un champ '.$key.' est refusé avec une route');
			} catch(\Exception $e) {
				$this->assertEquals('Field criterion excludes suggestionsUrl', $e->getMessage(), 'le refus d\'un champ '.$key);
			}

		}

	}

}
?>
