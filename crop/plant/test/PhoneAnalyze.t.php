<?php
namespace plant;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les espèces et les familles cultivées au téléphone : la surface de la saison, celle de la saison d'avant dessous, et sous le nom
 * ce qui s'est récolté ou les années de retour. La tête date la récolte quand une autre saison se lit à côté. La part de la
 * surface ne s'y écrit pas : le bureau la garde, comme le graphique.
 *
 * Les saisons sont écrites à la main, aucune base n'est lue. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=plant file=PhoneAnalyze
 */
class PhoneAnalyzeTest extends \Test {

	use \main\PhoneFixture;

	private const int SEASON = 2026;

	private const int GARLIC = 62101;
	private const int TOMATO = 62102;
	private const int SQUASH = 62103;

	/** L'adresse d'une espèce se compose sur la structure ouverte. */
	public function setUp(): void {
		\structure\Structure::setConnected(new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]));
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	public function testSpecies(): void {

		$ccCultivationPlant = $this->index([
			self::SEASON => [
				$this->buildPlant(self::TOMATO, 'Tomate <b>', 1500, ['kg' => 1240.4, 'unit' => 380.0]),
				$this->buildPlant(self::GARLIC, 'Ail', 400, NULL),
				$this->buildPlant(self::SQUASH, 'Courge', 100, ['unit' => 12.0]),
			],
			self::SEASON - 1 => [
				$this->buildPlant(self::TOMATO, 'Tomate <b>', 900, ['kg' => 777.0]),
				$this->buildPlant(self::GARLIC, 'Ail', 100, NULL),
			],
		], 'plant');

		$html = new AnalyzeUi()->getPlant(self::SEASON, $ccCultivationPlant, new \Search());

		$this->assertEquals([
			['Tomate <b>', '1 240 kg · 380 p.', '1 500 m²', '900 m²', $this->getUrl(self::TOMATO)],
			['Ail', '', '400 m²', '100 m²', $this->getUrl(self::GARLIC)],
			['Courge', '12 p.', '100 m²', '—', $this->getUrl(self::SQUASH)],
		], $this->getRows($html), 'chaque espèce ouvre sa page');

		$this->assertEquals([['Espèce', 'Récolté 2026', 'Surface 2026', '2025']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'la tête dit de quelle saison est la récolte');

		$this->assertFalse(str_contains($this->getTableText($this->getPhoneDocument($html)), '%'), 'aucune part au téléphone');

		foreach(['75 %', '20 %', '5 %', '90 %', '777'] as $value) {
			$this->assertTrue(str_contains($this->getTableText($this->getDesktopDocument($html)), $value), 'le bureau garde '.$value);
		}

	}

	/** Une première saison n'a rien à mettre dessous, ni tiret ni année. */
	public function testAFirstSeasonComparesNothing(): void {

		$html = new AnalyzeUi()->getPlant(self::SEASON, $this->index([self::SEASON => [$this->buildPlant(self::GARLIC, 'Ail', 400, NULL)]], 'plant'), new \Search());

		$this->assertEquals([['Ail', '', '400 m²', '', $this->getUrl(self::GARLIC)]], $this->getRows($html), 'les espèces');
		$this->assertEquals([['Espèce', 'Récolté', 'Surface 2026', '']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'la tête ne nomme pas une saison absente, et ne date pas la récolte');

		$html = new AnalyzeUi()->getFamily(self::SEASON, [], $this->index([self::SEASON => [$this->buildFamily(1, 'Alliacées', 400, 0)]], 'family'), new \Search());

		$this->assertEquals([['Alliacées', '', '400 m²', '', NULL]], $this->getRows($html), 'les familles');
		$this->assertEquals([['Famille', '', 'Surface 2026', '']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'leur tête non plus');

	}

	/** Les années de retour ne se calculent que sur les planches permanentes : ailleurs, la famille n'a que ses surfaces. */
	public function testFamilies(): void {

		$getHtml = fn(array $search) => new AnalyzeUi()->getFamily(self::SEASON, [
			self::SEASON => ['bedsArea' => 1200, 'bedsAreaAnnual' => 600],
			self::SEASON - 1 => ['bedsArea' => 900, 'bedsAreaAnnual' => 450],
		], $this->index([
			self::SEASON => [$this->buildFamily(1, 'Solanacées', 600, 500), $this->buildFamily(2, 'Alliacées', 300, 1200), $this->buildFamily(NULL, NULL, 100, 0)],
			self::SEASON - 1 => [$this->buildFamily(1, 'Solanacées', 500, 100)],
		], 'family'), new \Search($search));

		$this->assertEquals([
			['Solanacées', '', '600 m²', '500 m²', NULL],
			['Alliacées', '', '300 m²', '—', NULL],
			['Non renseignée', '', '100 m²', '—', NULL],
		], $this->getRows($getHtml([])), 'une famille n\'ouvre rien');

		$html = $getHtml(['use' => \series\Series::BED]);

		$this->assertEquals([
			// 1200 / 500 et 1200 / 1200
			['Solanacées', '2,4 ans', '600 m²', '500 m²', NULL],
			['Alliacées', '1,0 an', '300 m²', '—', NULL],
			['Non renseignée', '', '100 m²', '—', NULL],
		], $this->getRows($html), 'sur planches');

		$this->assertEquals([['Famille', 'Années de retour', 'Surface 2026', '2025']], $this->getPhoneCompareHeads($this->getPhoneDocument($html)), 'un nombre d\'années ne se date pas');

		$this->assertFalse(str_contains($this->getTableText($this->getPhoneDocument($html)), '%'), 'aucune part au téléphone');

		// 900 / 100
		foreach(['60 %', '30 %', '10 %', '100 %', '2,4', '9,0'] as $value) {
			$this->assertTrue(str_contains($this->getTableText($this->getDesktopDocument($html)), $value), 'le bureau garde '.$value);
		}

		$this->assertEquals([
			// 600 / 500 et 600 / 1200
			['Solanacées', '1,2 an', '600 m²', '500 m²', NULL],
			['Alliacées', '0,5 an', '300 m²', '—', NULL],
			['Non renseignée', '', '100 m²', '—', NULL],
		], $this->getRows($getHtml(['use' => \series\Series::BED, 'cycle' => \series\Series::ANNUAL])), 'les annuelles, sur la surface des annuelles');

		$this->assertEquals(['', '', ''], array_column($this->getRows($getHtml(['use' => \series\Series::BED, 'cycle' => \series\Series::PERENNIAL])), 1), 'les pérennes ne reviennent pas');

	}

	private function getUrl(int $plant): string {
		return PlantUi::url(new Plant(['id' => $plant]));
	}

	/** Le nom, la seconde ligne, la surface, celle d'avant et ce que le rang ouvre. */
	private function getRows(string $html): array {

		return array_map(fn(\Dom\Element $row) => [
			...array_map(fn(string $selector) => $this->getPhoneText($row->querySelector($selector)), ['.util-list-subject', '.util-annotation', '.util-table-stack-action-text', '.util-table-compare-before']),
			$row->querySelector('a.util-link-cover')?->getAttribute('href'),
		], iterator_to_array($this->getPhoneDocument($html)->querySelectorAll('tbody > tr')));

	}

	/** Le graphique voisin nomme lui aussi des parts : seul le tableau se lit. */
	private function getTableText(\Dom\HTMLDocument $document): string {
		return $this->getPhoneText($document->querySelector('table'));
	}

	private function buildPlant(int $id, string $name, int $area, ?array $harvested): \series\Cultivation {

		return new \series\Cultivation([
			'plant' => new Plant(['id' => $id, 'name' => $name, 'fqn' => NULL, 'vignette' => NULL, 'color' => '#aa0000', 'reference' => new \reference\Plant()]),
			'area' => $area,
			'harvested' => $harvested,
		]);

	}

	private function buildFamily(?int $id, ?string $name, int $area, int $areaPermanent): \series\Cultivation {

		return new \series\Cultivation([
			'family' => ($id === NULL) ? new \reference\PlantFamily() : new \reference\PlantFamily(['id' => $id, 'name' => $name]),
			'area' => $area,
			'areaPermanent' => $areaPermanent,
		]);

	}

	/** Par saison, puis par espèce ou par famille, comme les rend AnalyzeLib. */
	private function index(array $seasons, string $property): \Collection {

		$ccCultivation = new \Collection()->setDepth(2);

		foreach($seasons as $season => $cultivations) {

			$ccCultivation[$season] = new \Collection();

			foreach($cultivations as $eCultivation) {
				$ccCultivation[$season][$eCultivation[$property]->empty() ? '' : $eCultivation[$property]['id']] = $eCultivation;
			}

		}

		return $ccCultivation;

	}

}
?>
