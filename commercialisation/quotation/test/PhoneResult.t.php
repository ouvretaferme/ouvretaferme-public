<?php
namespace quotation;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/QuotableFixture.php';

/**
 * Les prix du moment au téléphone (`/ferme/{id}/releves-de-prix/resultats`) : un seul prix par rang, celui de la zone que
 * la tête nomme, avec ses producteurs et l'écart de la structure, et les produits que cette zone ne publie pas après les
 * autres. Le bureau garde ses colonnes. Le rendu à 360 px se juge dans Chrome.
 *
 * La page est rejouée sur un relevé du 15/01/2000, date que la base ne porte pas, et la recherche « zzTest » écarte les
 * cotations du référentiel. Les cotations du décor, par vente directe, tous modes confondus :
 * - blette : 3,00 € en France, 2,50 € en Auvergne, publiée aussi en Bretagne, et la structure la vend 2,00 € ;
 * - carotte : 1,40 € en France, rien en Auvergne, vendue 2,10 € ;
 * - endive : publiée nulle part, vendue 4,00 € ;
 * - navet : 2,00 € en France, 2,20 € en Auvergne, que la structure ne vend pas ;
 * - fève, hors saison : dernier prix le 27/09/1999, en France et en Auvergne ;
 * - gesse, hors saison : dernier prix le 20/09/1999, en France seulement.
 *
 * L'Occitanie n'a publié qu'à une autre date, la Normandie que pour un autre circuit, le Grand Est que pour un autre mode de
 * production, et la Corse rien : choisir l'une d'elles ne donnerait aucun prix à quoi se comparer. Un cas ajoute la
 * framboise, une cotation d'une autre filière que publient les seuls Pays de la Loire.
 *
 * Lancement : dev/test package=quotation file=PhoneResult
 */
class PhoneResultTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;
	use QuotableFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	const PAGE = '/ferme/{id}/releves-de-prix/resultats';

	const NOW = '2000-01-17 10:00:00';
	const DATE = '2000-01-15';

	/** @var array<string, Quotation> */
	private array $quotations;

	protected function getTransactionModel(): \ModuleModel {
		return new QuotationModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);
		$this->setUpQuotable(self::STRUCTURE);

		// Sans build() : il jugerait un consentement et une identité saisis, que le test fixe à des valeurs valides
		\structure\Structure::model()->update($this->eStructure, ['consentData' => TRUE, 'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR]), 'legalPostcode' => '63000', 'siret' => '00000009900015']);
		\structure\FeatureLib::updateFeature($this->eStructure, 'hasQuotation', TRUE);

		$this->quotations = [];

		foreach(['blette' => range(1, 12), 'carotte' => range(1, 12), 'endive' => range(1, 12), 'fève' => [5, 6, 7, 8, 9], 'gesse' => [5, 6, 7, 8, 9], 'navet' => range(1, 12)] as $name => $seasonMonths) {
			$this->quotations[$name] = $this->createQuotationBase('zzTest '.$name, $seasonMonths);
		}

		SuggestionLib::updateSectors($this->eStructure, ['sector' => [$this->getSectorBase(Sector::VEGETABLE)['id']]]);

		$this->publish('blette', 'FR', 3.00, 100);
		$this->publish('blette', 'AUV', 2.50, 20);
		$this->publish('blette', 'BRE', 2.80, 15);
		$this->publish('carotte', 'FR', 1.40, 40);
		$this->publish('navet', 'FR', 2.00, 60);
		$this->publish('navet', 'AUV', 2.20, 1);

		$this->publish('fève', 'FR', 5.00, 30, date: '1999-09-27');
		$this->publish('fève', 'AUV', 5.50, 12, date: '1999-09-27');
		$this->publish('gesse', 'FR', 8.00, 25, date: '1999-09-20');

		$this->publish('blette', 'OCC', 2.60, 14, date: '1999-09-27');
		$this->publish('blette', 'NOR', 2.10, 13, type: Reference::PRO);
		$this->publish('blette', 'GES', 3.40, 12, organic: Reference::YES);

		$this->sell('blette', 2.00);
		$this->sell('carotte', 2.10);
		$this->sell('endive', 4.00);

	}

	public function tearDown(): void {

		parent::tearDown();

		$this->forgetProductions($this->eStructure);
		\structure\FeatureLib::forget($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);

		// La page retient la région demandée dans l'adhésion, que le retour en arrière de la base ne rend pas à la mémoire
		\structure\MemberLib::clearCache();

	}

	public function testEachRowReadsThePriceOfTheComparedArea(): void {

		$this->assertEquals([
			['zzTest blette par kg', '100 producteurs', '3,00 €', '▼ 33 %'],
			['zzTest carotte par kg', '40 producteurs', '1,40 €', '▲ 50 %'],
			['zzTest navet par kg', '60 producteurs', '2,00 €', ''],
			['1 produit sans prix', 'Pas assez de producteurs'],
			['zzTest endive par kg', '', '', ''],
			['2 prix hors saison'],
			['zzTest fève par kg', '30 producteurs, dernier prix le 27/09/1999', '5,00 €', ''],
			['zzTest gesse par kg', '25 producteurs, dernier prix le 20/09/1999', '8,00 €', ''],
		], $this->getRows($this->render(['level' => \structure\Member::COUNTRY])), 'face à la France');

		$this->assertEquals([
			['zzTest blette par kg', '20 producteurs', '2,50 €', '▼ 20 %'],
			['zzTest navet par kg', '1 producteur', '2,20 €', ''],
			['2 produits sans prix', 'Pas assez de producteurs'],
			['zzTest carotte par kg', '', '', ''],
			['zzTest endive par kg', '', '', ''],
			['2 prix hors saison'],
			['zzTest fève par kg', '12 producteurs, dernier prix le 27/09/1999', '5,50 €', ''],
			['zzTest gesse par kg', 'Hors saison, reprise en mai', '', ''],
		], $this->getRows($this->render(['level' => \structure\Member::REGION])), 'face à l\'Auvergne, qui ne publie ni la carotte ni la gesse : le prix de la France ne prend pas leur place');

	}

	/** Les valeurs du bureau restent hors du rang, où elles se liraient à côté de celles que la tête nomme. */
	public function testARowShowsOnePriceAndOneDeviation(): void {

		$html = $this->render(['level' => \structure\Member::REGION]);
		$row = $this->getPhoneText($this->getPhoneTableRows($html)[0]);

		$this->assertEquals([1, 1], [mb_substr_count($row, '€'), mb_substr_count($row, '%')], $row);

	}

	/** Le prix que la structure donne se lit dans « Mes réponses », et là seulement, y compris sur un produit sans prix publié. */
	public function testMyAnswersKeepTheOwnPrice(): void {

		$html = $this->render(['level' => \structure\Member::REGION, 'mine' => '1']);

		$this->assertEquals([
			['zzTest blette par kg', '20 producteurs', '2,50 €', '▼ 20 % · 2,00 €'],
			['2 produits sans prix', 'Pas assez de producteurs'],
			['zzTest carotte par kg', '', '', '2,10 €'],
			['zzTest endive par kg', '', '', '4,00 €'],
		], $this->getRows($html), 'les trois produits vendus');

		$this->assertEquals([['Produit', '', 'Auvergne TTC', 'Votre écart · Votre prix']], $this->getHeads($html), 'la tête nomme les deux valeurs du bas');

	}

	public function testARowOpensTheProductOnTheAreaOfItsPrice(): void {

		$this->assertEquals(
			['blette' => 'FR', 'carotte' => 'FR', 'navet' => 'FR', 'fève' => 'FR', 'gesse' => 'FR'],
			$this->getOpened($this->render(['level' => \structure\Member::COUNTRY])),
			'face à la France ; l\'endive, publiée nulle part, n\'ouvre rien'
		);

		$opened = $this->getOpened($this->render(['level' => \structure\Member::REGION]), $links);

		$this->assertEquals(['blette' => 'AUV', 'navet' => 'AUV', 'carotte' => 'FR', 'fève' => 'AUV', 'gesse' => 'FR'], $opened, 'face à l\'Auvergne, un produit qu\'elle ne publie pas s\'ouvre sur la France');

		foreach($links as $name => $link) {

			$data = $this->open($link);

			$this->assertEquals([$this->quotations[$name]['id'], $opened[$name]], [$data->eQuotation['id'] ?? NULL, $data->filters['area']], 'le rang de '.$name.' ouvre sa fiche');

		}

	}

	/** Un choix qui ramènerait à la France passerait pour un geste sans effet. */
	public function testTheMenuOffersTheRegionsThatPublish(): void {

		$html = $this->render(['level' => \structure\Member::REGION]);

		$this->assertEquals([['Produit', '', 'Auvergne TTC', 'Votre écart']], $this->getHeads($html));
		$this->assertEquals(['France' => ['country', 'AUV', FALSE], 'Auvergne' => ['region', 'AUV', TRUE], 'Bretagne' => ['region', 'BRE', FALSE]], $this->getMenu($html), 'la zone lue est retenue');

		$html = $this->render(['level' => \structure\Member::REGION, 'region' => 'NOR', 'type' => Reference::PRO]);

		$this->assertEquals([['Produit', '', 'Normandie HT', 'Votre écart']], $this->getHeads($html));
		$this->assertEquals(['France' => ['country', 'NOR', FALSE], 'Normandie' => ['region', 'NOR', TRUE]], $this->getMenu($html), 'l\'autre circuit a ses régions');

	}

	/** Une région peut publier sans publier un seul prix de la filière lue. */
	public function testTheMenuKeepsToTheSectorOfTheList(): void {

		$this->quotations['framboise'] = $this->createQuotationBase('zzTest framboise', range(1, 12), Sector::FRUIT);

		$this->publish('framboise', 'FR', 9.00, 30);
		$this->publish('framboise', 'PDL', 8.50, 11);

		$getRegions = fn(string $sector): array => array_keys($this->getMenu($this->render(['level' => \structure\Member::REGION, 'sector' => (string)$this->getSectorBase($sector)['id']])));

		$this->assertEquals(['France', 'Pays de la Loire'], $getRegions(Sector::FRUIT), 'les fruits, que les Pays de la Loire publient');
		$this->assertEquals(['France', 'Auvergne', 'Bretagne'], $getRegions(Sector::VEGETABLE), 'les légumes, qu\'ils ne publient pas');

	}

	public function testARegionWithoutPricesIsSaidAndReadsTheCountry(): void {

		$html = $this->render(['level' => \structure\Member::REGION, 'region' => 'COR']);

		$this->assertEquals([['Produit', 'Aucun prix dans la région Corse', 'France TTC', 'Votre écart']], $this->getHeads($html));
		$this->assertEquals(['France', 'Auvergne', 'Bretagne'], array_keys($this->getMenu($html)), 'le menu mène aux régions qui publient');
		$this->assertEquals(['zzTest blette par kg', '100 producteurs', '3,00 €', '▼ 33 %'], $this->getRows($html)[0], 'le prix et l\'écart de la France');

		$this->assertEquals([['Produit', '', 'France TTC', 'Votre écart']], $this->getHeads($this->render(['level' => \structure\Member::COUNTRY, 'region' => 'COR'])), 'qui se compare à la France n\'a rien à apprendre de la Corse');

	}

	/** L'outre-mer est fermé à la lecture : ses structures lisent la France, comme une structure sans région, ou la région qu'elles demandent. */
	public function testAnOverseasStructureHasNoRegionOfItsOwn(): void {

		$heads = fn(?string $region): array => $this->getHeads($this->render(['level' => \structure\Member::REGION, 'region' => $region]));

		$this->assertEquals([['Produit', '', 'Auvergne TTC', 'Votre écart']], $heads(NULL), 'témoin : une structure d\'Auvergne lit sa région sans la demander');

		// Sans build() : il jugerait un code postal saisi, que le test fixe à une valeur valide de La Réunion
		\structure\Structure::model()->update($this->eStructure, ['legalPostcode' => '97410']);

		$this->assertEquals([['Produit', '', 'France TTC', 'Votre écart']], $heads(NULL));
		$this->assertEquals([['Produit', '', 'France TTC', 'Votre écart']], $heads('OM'), 'l\'outre-mer demandé');

		$html = $this->render(['region' => NULL]);

		$this->assertEquals([], $this->getMenu($html), 'aucun menu de régions');
		$this->assertEquals(['zzTest blette par kg', '3,00 €', '', '▼ 33 %', '100'], $this->getColumns($this->getDesktop($html))[0], 'au bureau, une seule colonne de prix');

		// En dernier : la page retient ce choix
		$this->assertEquals([['Produit', '', 'Auvergne TTC', 'Votre écart']], $heads('AUV'), 'une région ouverte demandée');
		$this->assertEquals([['Produit', '', 'Auvergne TTC', 'Votre écart']], $heads(NULL), 'puis retenue');

	}

	/** La phrase sur l'indice de confiance suit ses barres, que la liste du téléphone n'a pas. */
	public function testTheConfidenceSentenceFollowsItsMarks(): void {

		// Quatre cotations peu renseignées et une bien renseignée : la norme est basse, et seule la cinquième s'en écarte
		$this->publish('endive', 'FR', 3.00, 12);

		$this->quotations['panais'] = $this->createQuotationBase('zzTest panais', range(1, 12));
		$this->publish('panais', 'FR', 2.60, 200, confidence: 90);

		$html = $this->render(['level' => \structure\Member::COUNTRY]);

		$read = fn(\Dom\HTMLDocument $document): array => [
			$document->querySelectorAll('.quotation-table .util-confidence')->length,
			str_contains($this->getPhoneText($document->body), 'ordre de grandeur'),
			str_contains($this->getPhoneText($document->body), 'indice de confiance'),
		];

		$this->assertEquals([1, TRUE, TRUE], $read($this->getDesktop($html)), 'au bureau, la cotation mieux renseignée que les autres porte sa marque');
		$this->assertEquals([0, TRUE, FALSE], $read($this->getPhoneDocument($html)), 'au téléphone');

	}

	/** Qui ne donne pas ses prix lit ceux de la France, sans le choix d'une région ni la fiche d'un produit. */
	public function testAStructureWithoutPricesReadsTheCountryOnly(): void {

		\structure\FeatureLib::updateFeature($this->eStructure, 'hasQuotation', FALSE);

		$html = $this->render(['level' => \structure\Member::REGION, 'region' => 'AUV']);

		// La recherche ne lui est pas ouverte : la liste porte aussi les cotations du référentiel
		$this->assertEquals([['Produit', '', 'France TTC', '']], array_values(array_unique($this->getHeads($html), SORT_REGULAR)));
		$this->assertEquals([], $this->getMenu($html), 'aucun menu');
		$this->assertEquals([], $this->getOpened($html), 'aucun rang ne s\'ouvre');

		$this->assertEquals([
			['zzTest blette par kg', '100 producteurs', '3,00 €', ''],
			['zzTest carotte par kg', '40 producteurs', '1,40 €', ''],
			['zzTest navet par kg', '60 producteurs', '2,00 €', ''],
		], array_slice(array_values(array_filter($this->getRows($html), fn(array $row) => str_starts_with($row[0], 'zzTest'))), 0, 3));

	}

	/** Les rangs du bureau gardent leur ordre, leurs colonnes et leurs deux prix, sans rien de ce que le téléphone y ajoute. */
	public function testTheDesktopKeepsItsColumns(): void {

		$document = $this->getDesktop($this->render(['level' => \structure\Member::REGION, 'mine' => '1']));

		$this->assertEquals(['Produit', 'MoiPrix TTC', 'FrancePrix TTC', 'AUVPrix TTC', 'Votre positionAUV', 'Votre écartAUV', 'ProducteursAUV'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.quotation-table thead th'))));

		$this->assertEquals([
			['zzTest blette par kg', '2,00 €', '3,00 €', '2,50 €', '', '▼ 20 %', '20'],
			['zzTest carotte par kg', '2,10 €', '1,40 €', "\u{2014}", "\u{2014}", "\u{2014}", "\u{2014}"],
			['zzTest endive par kg', 'Pas assez de producteurs pour publier un prix'],
		], $this->getColumns($document), 'Mes réponses');

		$this->assertEquals([
			['zzTest blette par kg', '3,00 €', '2,50 €', '', '▼ 20 %', '20'],
			['zzTest carotte par kg', '1,40 €', "\u{2014}", "\u{2014}", "\u{2014}", "\u{2014}"],
			['zzTest endive par kg', 'Pas assez de producteurs pour publier un prix'],
			['zzTest navet par kg', '2,00 €', '2,20 €', "\u{2014}", "\u{2014}", '1'],
			['2 prix hors saison'],
			['zzTest fève par kgdernier prix le 27/09/1999', '5,00 €', '5,50 €', "\u{2014}", "\u{2014}", '12'],
			['zzTest gesse par kgdernier prix le 20/09/1999', '8,00 €', "\u{2014}"],
		], $this->getColumns($this->getDesktop($this->render(['level' => \structure\Member::REGION]))), 'Tous les produits');

	}

	/** Les collectes d'un réseau posent ces deux cellules dans leur propre tableau : chacune y porte son nom, que la tablette lit. */
	public function testTheCellsOfACollectKeepTheirName(): void {

		$tableUi = new TableUi();
		$eQuotation = new Quotation(['deviation' => -0.2]);

		$read = function(string $html): array {
			$cell = $this->getServedDocument($html)->body->firstElementChild;
			return [$cell->getAttribute('data-head'), $this->getPhoneText($cell)];
		};

		$this->assertEquals(['Votre position', ''], $read($tableUi->getPositionCell($eQuotation, TRUE, stack: TRUE)));
		$this->assertEquals(['Votre écart', '▼ 20 %'], $read($tableUi->getDeviationCell($eQuotation, TRUE, stack: TRUE)));

	}

	/** Le téléphone lit l'année sur un dessin à sa mesure, et chaque dessin se découpe par son propre cadre. */
	public function testTheYearIsDrawnForEachScreen(): void {

		$html = $this->render(['quotation' => (string)$this->quotations['blette']['id']]);

		$months = [];

		foreach(['desktop' => $this->getDesktop($html), 'phone' => $this->getPhoneDocument($html)] as $screen => $document) {

			foreach($document->querySelectorAll('.hide-md-up') as $node) {
				if($screen === 'desktop') {
					$node->remove();
				}
			}

			$charts = $document->querySelectorAll('.quotation-chart svg:has(clipPath)');

			$this->assertEquals(1, $charts->length, $screen.' : un seul dessin de l\'année');

			$frame = $charts[0]->querySelector('clipPath')->id;

			$this->assertEquals('url(#'.$frame.')', $charts[0]->querySelector('g')->getAttribute('clip-path'), $screen.' : le dessin prend son cadre');
			$this->assertEquals(1, $this->getServedDocument($html)->querySelectorAll('#'.$frame)->length, $screen.' : un cadre par identifiant');

			$months[$screen] = array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($charts[0]->querySelectorAll('text'))), fn(string $text) => preg_match('/^\p{L}/u', $text) === 1));

		}

		$this->assertEquals(12, count($months['desktop']), 'les douze mois au bureau');
		$this->assertEquals([$months['desktop'][0], $months['desktop'][2], $months['desktop'][4], $months['desktop'][6], $months['desktop'][8], $months['desktop'][10]], $months['phone'], 'un mois sur deux au téléphone');

	}

	/** Une barre retirée ferait lire une dispersion fausse : seul l'axe s'allège. */
	public function testTheDistributionKeepsItsBarsOnAPhone(): void {

		$bins = ['counts' => [2, 4, 8, 12, 9, 5, 3, 1], 'low' => 1.05, 'high' => 1.85, 'width' => 0.10, 'peak' => 12, 'total' => 44, 'deviation' => 0.2];

		$read = function(array $bins, bool $phone): array {

			$document = $this->getServedDocument(new ChartUi()->getDistribution($bins, ['median' => 1.40], 1.30, $phone));
			$axis = array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.quotation-chart-axis')));

			return [
				'bars' => array_map(fn(\Dom\Element $bar) => $bar->getAttribute('data-range').' '.$bar->getAttribute('data-count'), iterator_to_array($document->querySelectorAll('.quotation-chart-bar'))),
				'prices' => count(array_filter($axis, fn(string $text) => str_contains($text, ','))),
			];

		};

		$desktop = $read($bins, FALSE);
		$phone = $read($bins, TRUE);

		$this->assertEquals(8, count($phone['bars']));
		$this->assertEquals($desktop['bars'], $phone['bars'], 'les mêmes barres');
		$this->assertEquals([5, 5], [$desktop['prices'], $phone['prices']], 'huit classes : une borne sur deux aux deux largeurs');

		$bins['counts'] = [2, 4, 8, 12, 9];
		$bins['high'] = 1.55;

		$this->assertEquals([6, 3], [$read($bins, FALSE)['prices'], $read($bins, TRUE)['prices']], 'cinq classes : une borne sur deux au téléphone seulement');

	}

	private function publish(string $name, string $area, float $price, int $structures, string $date = self::DATE, string $type = Reference::PRIVATE, string $organic = Reference::ALL, int $confidence = 0): void {

		// Sans build() : aucun formulaire ne pose un relevé, que la nuit calcule
		ReferenceLib::create(new Reference([
			'date' => $date,
			'quotation' => $this->quotations[$name],
			'type' => $type,
			'level' => QuotationSetting::getLevel($area),
			'area' => $area,
			'organic' => $organic,
			'price' => $price,
			'productPrice' => $price,
			'structures' => $structures,
			'confidence' => $confidence,
		]));

	}

	private function sell(string $name, float $price): void {

		// Sans build() : il jugerait un prix saisi, que le test fixe à une valeur valide
		SuggestionLib::create(new Suggestion([
			'structure' => $this->eStructure,
			'quotation' => $this->quotations[$name],
			'type' => Suggestion::PRIVATE,
			'startsAt' => '2000-01-01',
			'endsAt' => '2000-03-01',
			'price' => $price,
			'updatedAt' => '2000-01-01 08:00:00',
		]));

	}

	private function replay(array $input): \ViewAction {

		$input += [
			'id' => (string)$this->eStructure['id'],
			'organic' => Reference::ALL,
			'type' => Reference::PRIVATE,
			'region' => 'AUV',
			'search' => 'zzTest',
		];

		// Un paramètre à NULL n'est pas dans l'adresse
		$thrown = $this->replayPage('quotation/result', self::PAGE, 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), array_filter($input, fn(?string $value): bool => $value !== NULL));

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('la page des prix du moment : '.$this->describeThrown($thrown));
		}

		return $thrown;

	}

	private function render(array $input): string {
		return $this->renderReplayed($this->replay($input), 'quotation/result', self::PAGE);
	}

	/** Ce que la page prépare à l'adresse d'un lien. */
	private function open(string $link): \stdClass {

		parse_str(parse_url($link, PHP_URL_QUERY), $query);

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->replay($query));

	}

	/** Les rangs du téléphone dans l'ordre où la feuille du design system les montre, le `tbody` rangé par `--util-table-compare-rank`. */
	private function getPhoneTableRows(string $html): array {

		$rows = [];

		foreach($this->getPhoneDocument($html)->querySelectorAll('.util-table-compare > tbody') as $tbody) {

			$rank = preg_match('/--util-table-compare-rank: (\d+)/', $tbody->getAttribute('style') ?? '', $match) ? (int)$match[1] : 0;

			$rows[$rank] = [...($rows[$rank] ?? []), ...iterator_to_array($tbody->children)];

		}

		ksort($rows);

		return array_merge(...$rows);

	}

	/** @return array[] Le nom, ce qui est dessous, le prix et ce qui est dessous ; un titre et sa raison ; le bouton du repli */
	private function getRows(string $html): array {

		return array_map(function(\Dom\Element $row): array {

			$annotation = implode(', ', array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.util-annotation'))));

			if($row->classList->contains('tr-title')) {
				return [mb_substr($this->getPhoneText($row), 0, -mb_strlen($annotation)), $annotation];
			}

			if($row->classList->contains('quotation-table-row') === FALSE) {
				return [$this->getPhoneText($row)];
			}

			return [
				$this->getPhoneText($row->querySelector('.util-list-subject')),
				$annotation,
				$this->getPhoneText($row->querySelector('.util-table-stack-action-text')),
				$this->getPhoneText($row->querySelector('.util-table-compare-before')),
			];

		}, $this->getPhoneTableRows($html));

	}

	/** @return array<string, string> La zone de la fiche qu'ouvre chaque rang, par cotation, et `$links` leurs adresses */
	private function getOpened(string $html, ?array &$links = NULL): array {

		$links = [];

		foreach($this->getPhoneTableRows($html) as $row) {

			$link = $row->querySelector('a.util-link-cover[href]');

			if($link !== NULL) {

				preg_match('/zzTest (\S+)/u', $this->getPhoneText($row), $match);
				$links[$match[1]] = $link->getAttribute('href');

			}

		}

		return array_map(function(string $link): string {
			parse_str(parse_url($link, PHP_URL_QUERY), $query);
			return $query['area'];
		}, $links);

	}

	/** La tête de la liste, sans les choix de son menu. */
	private function getHeads(string $html): array {

		$document = $this->getPhoneDocument($html);

		foreach($document->querySelectorAll('.util-table-compare .dropdown-list') as $node) {
			$node->remove();
		}

		return $this->getPhoneCompareHeads($document);

	}

	/** @return array<string, array{0: string, 1: string, 2: bool}> Le niveau et la région que demande chaque choix, et s'il est retenu */
	private function getMenu(string $html): array {

		$menu = [];

		foreach($this->getPhoneDocument($html)->querySelectorAll('.util-table-compare > thead .dropdown-item') as $item) {
			parse_str(parse_url($item->getAttribute('href'), PHP_URL_QUERY), $query);
			$menu[$this->getPhoneText($item)] = [$query['level'], $query['region'], $item->classList->contains('selected')];
		}

		return $menu;

	}

	/** Une liste en `util-table-stack-md-down` passe en table à 992 px, où elle cache les cellules du téléphone. */
	private function getDesktop(string $html): \Dom\HTMLDocument {

		$document = $this->getDesktopDocument($html);

		// La variation a sa colonne ou non selon l'environnement (FEATURE_QUOTATION_VARIATION), et les choix d'un menu ne se
		// montrent qu'ouverts
		foreach($document->querySelectorAll('.util-table-stack-md-down .util-table-stack-card-only, .quotation-table-evolution, .dropdown-list') as $node) {
			$node->remove();
		}

		return $document;

	}

	private function getColumns(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)),
			iterator_to_array($document->querySelectorAll('.quotation-table > tbody > tr'))
		);

	}

}
?>
