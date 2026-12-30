<?php
namespace plant;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le prévisionnel financier au téléphone. Au Réalisé, la courbe des ventes accompagne le nom de l'espèce et leur montant,
 * et une tête nomme une fois les prévus et les prix rangés dessous. À la reprise du plan de paniers, les espèces qui
 * entrent au prévisionnel et celles qui y sont déjà forment deux groupes, qui le disent une fois.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sauf ce que le bureau garde, lu sur la page servie. Le
 * rendu à 360 px se juge dans Chrome. Espèces, ventes et prévisions sont écrites à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=plant file=PhoneForecast
 */
class PhoneForecastTest extends \Test {

	use \main\PhoneFixture;

	private const int TOMATO = 1;
	private const int SQUASH = 2;

	/** Chaque nom de valeur se lit une fois, en tête, et chaque carte garde sa courbe, ses ventes, ses prévus et ses prix. */
	public function testSoldNamesEachValueOnce(): void {

		$html = $this->getSold([
			ForecastSoldLib::GOAL => ['sold' => 120.0, 'plants' => [self::TOMATO => $this->getRow(300.0, 400.0, 120.0, [3.36], [2.1])]],
			ForecastSoldLib::WITHOUT => ['sold' => 80.0, 'plants' => [self::SQUASH => $this->getRow(NULL, NULL, 80.0, [], [])]],
		], hasVat: TRUE);

		$document = $this->getPhoneDocument($html);

		$this->assertEquals(['Objectif', 'Plan de culture', 'Prix particulier TTC', 'Prix pro HT'], $this->getPhoneHead($document), 'la tête nomme les quatre valeurs');

		$none = $this->getPhoneText($this->getServedDocument(ForecastUi::getNone())->body);
		$cards = $this->getCards($document);

		$this->assertEquals([
			['Tomate <b>', '120 €', ['300 €', '400 €', '3,36 €', '2,10 €']],
			['Courge', '80 €', [$none, $none, $none, $none]],
		], $cards, 'chaque espèce, ses ventes, puis ses quatre valeurs dans l\'ordre de la tête');

		$this->assertEquals(2, $document->querySelectorAll('tr.tr-sub .util-curve')->length, 'chaque espèce garde la courbe de ses ventes');

		foreach($document->querySelectorAll('tr.tr-sub') as $row) {
			$this->assertFalse(str_contains($this->getPhoneText($row), 'Prix particulier'), 'aucune carte ne redit le nom d\'un prix');
		}

	}

	/** Sans aucun objectif, ni objectif ni plan de culture à lire au téléphone : la tête et les cartes n'ont que les prix. */
	public function testSoldWithoutGoalKeepsThePrices(): void {

		$html = $this->getSold([
			ForecastSoldLib::WITHOUT => ['sold' => 80.0, 'plants' => [self::SQUASH => $this->getRow(NULL, NULL, 80.0, [4.5], [])]],
		], hasVat: FALSE);

		$document = $this->getPhoneDocument($html);

		$this->assertEquals(['Prix particulier', 'Prix pro'], $this->getPhoneHead($document));

		$none = $this->getPhoneText($this->getServedDocument(ForecastUi::getNone())->body);

		$this->assertEquals([['Courge', '80 €', ['4,50 €', $none]]], $this->getCards($document), 'deux valeurs sous deux noms');

		$served = $this->getServedDocument($html);

		$this->assertEquals(8, $served->querySelector('tr.tr-sub')->children->length, 'le bureau garde ses colonnes');

	}

	/**
	 * Une saison sans aucune vente n'a pas de prix à lire au téléphone. Dès qu'une espèce est vendue, avec ou sans objectif, les
	 * deux y sont, même quand un avoir a effacé la vente.
	 */
	public function testSoldWithoutSalesKeepsTheGoals(): void {

		$getGroups = fn(?float $sold, array $private) => [ForecastSoldLib::GOAL => ['sold' => $sold ?? 0.0, 'plants' => [
			self::TOMATO => $this->getRow(300.0, 400.0, NULL, [], []),
			self::SQUASH => $this->getRow(NULL, 90.0, $sold, $private, []),
		]]];

		$none = $this->getPhoneText($this->getServedDocument(ForecastUi::getNone())->body);

		$html = $this->getSold($getGroups(NULL, []), hasVat: TRUE);
		$document = $this->getPhoneDocument($html);

		$this->assertEquals(['Objectif', 'Plan de culture'], $this->getPhoneHead($document), 'la tête ne nomme que les deux prévus');
		$this->assertEquals([
			['Tomate <b>', $none, ['300 €', '400 €']],
			['Courge', $none, [$none, '90 €']],
		], $this->getCards($document), 'sans aucune vente');

		$getColumns = fn(string $html) => array_map(fn(\Dom\Element $row) => $row->children->length, iterator_to_array($this->getServedDocument($html)->querySelectorAll('tr.tr-sub')));

		$this->assertEquals([8, 8], $getColumns($html), 'le bureau garde ses colonnes');

		$document = $this->getPhoneDocument($this->getSold($getGroups(50.0, [2.5]), hasVat: TRUE));

		$this->assertEquals(['Objectif', 'Plan de culture', 'Prix particulier TTC', 'Prix pro HT'], $this->getPhoneHead($document));
		$this->assertEquals([
			['Tomate <b>', $none, ['300 €', '400 €', $none, $none]],
			['Courge', '50 €', [$none, '90 €', '2,50 €', $none]],
		], $this->getCards($document), 'une seule espèce vendue suffit');

		$tomato = [ForecastSoldLib::GOAL => ['sold' => 0.0, 'plants' => [self::TOMATO => $this->getRow(300.0, 400.0, NULL, [], [])]]];

		$this->assertEquals([
			['Tomate <b>', $none, ['300 €', '400 €', $none, $none]],
			['Courge', '50 €', [$none, $none, '2,50 €', $none]],
		], $this->getCards($this->getPhoneDocument($this->getSold($tomato + [
			ForecastSoldLib::WITHOUT => ['sold' => 50.0, 'plants' => [self::SQUASH => $this->getRow(NULL, NULL, 50.0, [2.5], [])]],
		], hasVat: TRUE))), 'la seule espèce vendue n\'a pas d\'objectif');

		$document = $this->getPhoneDocument($this->getSold($getGroups(0.0, []), hasVat: TRUE));

		$this->assertEquals(['Objectif', 'Plan de culture', 'Prix particulier TTC', 'Prix pro HT'], $this->getPhoneHead($document), 'un avoir égal à la vente');
		$this->assertEquals(['Courge', '0 €', [$none, '90 €', $none, $none]], $this->getCards($document)[1], 'la vente effacée se lit à zéro');

	}

	/** Une nouvelle ligne ne se dit plus sur chaque espèce : son groupe la dit, et chaque case garde sa clé. */
	public function testCompositionGroupsTheNewLines(): void {

		$cForecast = new \Collection([
			'1-kg' => $this->getForecast(NULL, 'Tomate <b>', 120, FALSE),
			'2-kg' => $this->getForecast(41, 'Courge', 60, TRUE),
			'3-kg' => $this->getForecast(NULL, 'Radis', 30, FALSE),
		]);

		$this->assertEquals([
			'Nouvelles lignes 2' => ['1-kg' => 'Tomate <b>', '3-kg' => 'Radis'],
			'Déjà au prévisionnel 1' => ['2-kg' => 'Courge'],
		], $this->getCompositionGroups($cForecast));

	}

	/** Un groupe vide n'a pas de titre. */
	public function testCompositionHidesAnEmptyGroup(): void {

		$this->assertEquals([
			'Nouvelles lignes 1' => ['1-kg' => 'Radis'],
		], $this->getCompositionGroups(new \Collection(['1-kg' => $this->getForecast(NULL, 'Radis', 30, FALSE)])));

		$this->assertEquals([
			'Déjà au prévisionnel 1' => ['2-kg' => 'Courge'],
		], $this->getCompositionGroups(new \Collection(['2-kg' => $this->getForecast(41, 'Courge', 60, TRUE)])));

	}

	/** La valeur qu'une ligne remplacerait se lit sous son champ, et une ligne qui entre au prévisionnel n'en a pas. */
	public function testCompositionGivesTheValueItReplaces(): void {

		$cForecast = new \Collection([
			'1-kg' => $this->getForecast(NULL, 'Radis', 30, FALSE),
			'2-kg' => $this->getForecast(41, 'Courge', 60, TRUE),
		]);

		$document = $this->getPhoneDocument(new ForecastUi()->getComposition($this->getStructure(), 2026, $cForecast)->body);

		$this->assertEquals([
			'quantity[1-kg]' => '',
			'quantity[2-kg]' => 'Actuellement 10 kg',
		], array_column(array_map(fn(\Dom\Element $wrapper) => [
			$wrapper->getAttribute('data-wrapper'),
			$this->getPhoneText($wrapper->querySelector('.form-info')),
		], iterator_to_array($document->querySelectorAll('[data-wrapper^="quantity["]'))), 1, 0));

	}

	private function getStructure(): \structure\Structure {
		return new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER, 'hasVat' => FALSE]);
	}

	/** Le tableau du Réalisé. `ForecastSoldLib::compute()` rend toujours les deux groupes, celui qu'un cas ne nomme pas est vide. */
	private function getSold(array $groups, bool $hasVat): string {

		$groups += [ForecastSoldLib::GOAL => ['sold' => 0.0, 'plants' => []], ForecastSoldLib::WITHOUT => ['sold' => 0.0, 'plants' => []]];

		$cPlant = new \Collection([
			self::TOMATO => new Plant(['id' => self::TOMATO, 'fqn' => NULL, 'vignette' => NULL, 'name' => 'Tomate <b>']),
			self::SQUASH => new Plant(['id' => self::SQUASH, 'fqn' => NULL, 'vignette' => NULL, 'name' => 'Courge']),
		]);

		return new ForecastSoldUi()->getList($this->getStructure(), 2026, $groups, $cPlant, ForecastSoldLib::getSearch(NULL), $hasVat);

	}

	/** Les ventes d'une espèce, sans plan de culture à date, dont l'écart n'est pas éprouvé ici, et ses prix sans unité. */
	private function getRow(?float $forecast, ?float $planned, ?float $sold, array $private, array $pro): array {

		$getPrices = fn(array $prices) => array_map(fn(float $price) => ['unit' => new \product\Unit(), 'price' => $price, 'forecast' => NULL], $prices);

		return [
			'forecast' => $forecast, 'planned' => $planned, 'plannedToDate' => NULL, 'sold' => $sold,
			'soldCumulated' => ['2026-05' => ($sold ?? 0.0) / 2, '2026-06' => $sold ?? 0.0, '2026-07' => NULL],
			'prices' => [\selling\Sale::PRIVATE => $getPrices($private), \selling\Sale::PRO => $getPrices($pro)],
		];

	}

	/** Chaque carte du Réalisé : l'espèce, ses ventes, puis les valeurs que la tête nomme. */
	private function getCards(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.util-list-subject')),
			$this->getPhoneText($row->querySelector('.forecast-sold-sales')),
			array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('[data-label]'))),
		], iterator_to_array($document->querySelectorAll('tr.tr-sub')));

	}

	private function getForecast(?int $id, string $name, int $quantity, bool $replacesValue): Forecast {

		return new Forecast([
			'id' => $id,
			'plant' => new Plant(['id' => crc32($name), 'fqn' => NULL, 'vignette' => NULL, 'name' => $name]),
			'unit' => Forecast::KG,
			'quantity' => ($id === NULL) ? NULL : 10,
			'privatePrice' => NULL,
			'composition' => ['quantity' => $quantity],
			'replacesValue' => $replacesValue,
		]);

	}

	/** Par titre de groupe, l'espèce que nomme chaque case à cocher. */
	private function getCompositionGroups(\Collection $cForecast): array {

		$document = $this->getPhoneDocument(new ForecastUi()->getComposition($this->getStructure(), 2026, $cForecast)->body);

		$groups = [];
		$title = '';

		foreach($document->querySelectorAll('tbody > tr') as $row) {

			if($row->classList->contains('tr-title')) {
				$title = $this->getPhoneText($row);
				$groups[$title] = [];
			} else {
				$groups[$title][$row->querySelector('input[name="forecasts[]"]')?->getAttribute('value')] = $this->getPhoneText($row->querySelector('td:nth-child(2)'));
			}

		}

		return $groups;

	}

}
?>
