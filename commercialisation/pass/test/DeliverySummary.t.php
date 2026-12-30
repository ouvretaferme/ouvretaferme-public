<?php
namespace pass;

/**
 * La synthèse et la feuille de distribution des dates cochées dans l'onglet « Livraisons » (`summary`, `getPdfDates`) :
 *
 * - la synthèse compte les livrées et celles à faire, et son montant est la somme de ceux de l'onglet ;
 * - un client de deux abonnements ou de deux dates n'y a qu'une ligne par produit, deux clients du même nom en gardent deux ;
 * - elle ne crée aucune vente, s'ouvre à qui lit l'onglet, et se lit en autant de requêtes pour trois abonnements que pour cinq ;
 * - la feuille sort chaque date une fois, dans l'ordre, avec ce que chaque abonné doit ce jour-là, saute une date vide, et
 *   reste à qui écrit les ventes ;
 * - à une seule date, elle est celle de la page de cette date ;
 * - sans livraison à sortir, avec trop de livraisons ou de dates, ou sur une structure sans les abonnements, elle refuse.
 *
 * Rose souscrit le dimanche 29 novembre 2026 à deux offres qui livrent chaque jeudi du 10 au 31 décembre, et Luc à la
 * première. Une livraison porte une courgette et deux salades, et vaut 7,50 €. L'horloge passe au 10.
 *
 * Lancement : dev/test package=pass file=DeliverySummary
 */
class DeliverySummaryTest extends DeliveryDateFixtureTest {

	const SUBSCRIBED = '2026-11-29';
	const NEXT = '2026-12-17';

	public function testSummary(): void {

		[$ePass] = $this->subscribeThree();

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::DATE)), 'décor : une livrée le 10');

		$sales = \selling\Sale::model()->whereStructure($this->eStructure)->count();

		$data = $this->getViewData($this->runRoute('summary', implode(',', [self::NEXT, self::DATE, self::DATE])));

		$this->assertEquals([self::DATE => ['open' => 2, 'done' => 1], self::NEXT => ['open' => 3, 'done' => 0]], $data->dates, 'les deux dates, dans l\'ordre et une fois');
		$this->assertEquals([22.5, 22.5], [$data->turnovers[self::DATE], $data->turnovers[self::NEXT]], 'trois livraisons à 7,50 € chacune, la livrée comprise');

		$this->assertEquals([
			'Courgette du décor' => ['Luc' => 2.0, 'Rose' => 4.0],
			'Salade du décor' => ['Luc' => 4.0, 'Rose' => 8.0],
		], $this->readItems($data->ccItemProduct), 'les quatre livraisons de Rose sur une ligne par produit');

		$this->assertEquals([['Luc', 2], ['Rose', 2]], array_values($data->ccItemCustomer->makeArray(fn(\Collection $cItem) => [$cItem->first()['customer']['firstName'], $cItem->count()])), 'un bloc par client');
		$this->assertEquals($sales, \selling\Sale::model()->whereStructure($this->eStructure)->count(), 'aucune vente créée');

		$text = self::readRendered($this->runOpen(fn() => $this->renderPanel('pass/delivery', 'summary', ['structure' => (string)$this->eStructure['id'], 'dates' => self::DATE.','.self::NEXT])));

		$this->assertTrue(str_contains($text, 'Total 5 1 45,00 € TTC'), 'le total des dates : '.$text);

	}

	/** Deux fiches au nom de Rose, abonnées à la même offre. */
	public function testSameName(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createThursdayOffer();

		foreach([1, 2] as $rank) {
			$this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Rose', 'De la synthèse'));
		}

		$this->setClock(self::DATE);

		$data = $this->getViewData($this->runRoute('summary', self::DATE));

		$this->assertEquals([2, 2], [$data->ccItemCustomer->count(), $data->ccItemProduct->first()->count()], 'deux blocs, et deux lignes par produit');

	}

	/** Les livraisons du 10 y sont restées, leurs offres ayant fermé la date. */
	public function testClosedDateLeftOut(): void {

		[$ePass, $ePassSecond] = $this->subscribeThree();

		// Écrit sans DeliveryLib::closeDate(), qui reporterait les livraisons
		foreach([$ePass, $ePassSecond] as $ePassClosed) {
			Offer::model()->update($ePassClosed['offer'], ['closedDates' => [self::DATE]]);
		}

		$this->assertEquals([self::NEXT], array_keys($this->getViewData($this->runRoute('summary', self::DATE.','.self::NEXT))->dates), 'seule la date ouverte');
		$this->assertEquals([self::NEXT], array_keys($this->getSheets([self::DATE, self::NEXT])), 'sur la feuille aussi');

		$this->assertEquals([\FailAction::class, ['Delivery::selection']], $this->describeAction($this->runRoute('pdfDates', self::DATE.',2026-12-11')), 'sans aucune livraison à sortir, la feuille refuse au lieu de sortir vide');

	}

	/** Trois livraisons le 10, et le 17 ce qui manque pour en avoir une de trop aux deux dates. */
	public function testSheetMax(): void {

		[$ePass] = $this->subscribeThree();

		$cDelivery = new \Collection();

		for($number = 3 + 3; $number <= PassSetting::SHEET_MAX; $number++) {
			$cDelivery[] = new Delivery(['pass' => $ePass, 'structure' => $this->eStructure, 'position' => 200, 'date' => self::NEXT, 'dateInitial' => self::NEXT]);
		}

		// Sans PassLib::create() : la feuille ne lit ici que leur nombre
		Delivery::model()->insert($cDelivery);

		$cOffer = OfferLib::getByStructure($this->eStructure);
		$accept = fn(array $dates): bool => DeliveryLib::acceptSheet(DeliveryLib::getStates($this->eStructure, $dates, $cOffer));

		$this->assertEquals([TRUE, FALSE], [$accept([self::NEXT]), $accept([self::DATE, self::NEXT])], 'le 17 tient seul, avec le 10 il y en a une de trop');

		$this->assertEquals(
			[['Delivery::sheet.max', 'Une feuille de distribution ne peut pas dépasser 2 500 livraisons. Choisissez moins de dates.']],
			array_map(fn(array $refusal) => str_replace(["\u{A0}", "\u{202F}"], ' ', $refusal), $this->readPanelRefusal($this->runRoute('pdfDates', self::DATE.','.self::NEXT))),
			'la route refuse avant de sortir le PDF'
		);

		$state = fn(int $count): array => [self::DATE => [\selling\Sale::CONFIRMED => ['count' => $count - 1, 'ids' => '', 'unsold' => 0], \selling\Sale::DELIVERED => ['count' => 1, 'ids' => '', 'unsold' => 0]]];

		$this->assertEquals([TRUE, FALSE], [DeliveryLib::acceptSheet($state(PassSetting::SHEET_MAX)), DeliveryLib::acceptSheet($state(PassSetting::SHEET_MAX + 1))], 'à la limite, elle sort, livrées comprises');

	}

	public function testPackageClosed(): void {

		$this->subscribeThree();

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runRoute('summary', self::DATE)), 'témoin : ouvert');

		$structures = PassSetting::$structures;
		PassSetting::$structures = [];

		try {
			$actions = array_map(fn(string $route) => $this->describeAction($this->runPage('pass/delivery', $route, 'GET', ['structure' => (string)$this->eStructure['id'], 'dates' => self::DATE])), ['summary', 'pdfDates']);
		} finally {
			PassSetting::$structures = $structures;
		}

		$this->assertEquals([[\NotExistsAction::class], [\NotExistsAction::class]], $actions, 'fermé, ni synthèse ni feuille');

	}

	public function testQueries(): void {

		[$ePass] = $this->subscribeThree();

		$eOffer = $this->loadOffer($ePass['offer']);
		$cOffer = OfferLib::getByStructure($this->eStructure);

		$count = fn(array $dates): int => $this->countQueries(fn() => DeliveryLib::getItemsByProduct(DeliveryLib::getByDates($this->eStructure, $dates, $cOffer)));

		$queries = $count([self::DATE]);

		foreach(['Ana', 'Zoé'] as $firstName) {
			$this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer($firstName, 'De la synthèse'));
		}

		$this->assertEquals($queries, $count([self::DATE, self::NEXT]), 'autant de requêtes pour deux dates et cinq abonnements');

	}

	/** 30 € en deux échéances, aux livraisons des 10 et 24 décembre, la première réglée à la souscription. */
	public function testSheets(): void {

		$this->setClock(self::SUBSCRIBED);
		$this->subscribe($this->createThursdayOffer(), ['startAt' => self::DATE, 'payments' => 2] + $this->getPaid(self::SUBSCRIBED), $this->createCustomer('Rose', 'De la synthèse'), invoiced: FALSE);
		$this->setClock(self::DATE);

		$sheets = $this->getSheets(['2026-12-24', self::DATE, '2026-12-11', self::DATE]);

		$this->assertEquals([self::DATE, '2026-12-24'], array_keys($sheets), 'chaque date une fois, dans l\'ordre, sans celle où personne n\'est livré');
		$this->assertEquals([0, 1], array_column($sheets, 'unpaid'), 'rien à régler le 10, la seconde échéance le 24');

		$html = new DeliveryUi()->getPdfDates($this->eStructure, $sheets, FALSE);

		$this->assertEquals([2, FALSE], [self::parseRendered($html)->querySelectorAll('.pass-sheet-pdf')->length, str_contains(self::readRendered($this->findRendered($html, '.pdf-footer')->innerHTML), '2026')], 'deux feuilles, et aucune date dans le pied commun');

		$sheet = $this->getSheets([self::DATE]);

		$this->assertEquals(
			new DeliveryUi()->getPdf($this->eStructure, self::DATE, ...$sheet[self::DATE], phone: FALSE),
			new DeliveryUi()->getPdfDates($this->eStructure, $sheet, FALSE),
			'une seule date sort comme depuis sa page'
		);

	}

	public function testInvalidDates(): void {

		$this->setClock(self::DATE);

		$days = array_map(fn(int $day) => date('Y-m-d', strtotime(self::DATE.' + '.$day.' days')), range(0, PassSetting::DATES_MAX));

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runRoute('summary', implode(',', array_slice($days, 1)))), 'témoin : à la limite, la synthèse s\'ouvre');

		foreach([implode(',', $days), '', 'toutes', '2026-11-31', self::DATE.',toutes'] as $dates) {
			foreach(['summary', 'pdfDates'] as $route) {
				$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->runRoute($route, $dates)), $route.' « '.mb_strimwidth($dates, 0, 40).' »');
			}
		}

	}

	public function testReader(): void {

		$this->subscribeThree();

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(function() {
			$this->assertEquals([[\ViewAction::class], [\NotAllowedAction::class]], [$this->describeAction($this->runRoute('summary', self::DATE)), $this->describeAction($this->runRoute('pdfDates', self::DATE))], 'la synthèse s\'ouvre, la feuille non');
		});

	}

	/** @return array{0: Pass, 1: Pass, 2: Pass} Rose, Rose encore, puis Luc */
	private function subscribeThree(): array {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createThursdayOffer();
		$eCustomer = $this->createCustomer('Rose', 'De la synthèse');

		$passes = [
			$this->subscribe($eOffer, ['startAt' => self::DATE], $eCustomer),
			$this->subscribe($this->createThursdayOffer(), ['startAt' => self::DATE], $eCustomer),
			$this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Luc', 'De la synthèse')),
		];

		$this->setClock(self::DATE);

		return $passes;

	}

	private function createThursdayOffer(): Offer {
		return $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4, 'price' => 30.0]);
	}

	private function runRoute(string $route, string $dates): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', $route, 'GET', ['structure' => (string)$this->eStructure['id'], 'dates' => $dates]));
	}

	// Les feuilles que la route distante prépare sur l'adresse que signe `pdfDates`, comme Puppeteer la lit
	private function getSheets(array $dates): array {

		$url = \Lime::signRemote('selling', DeliveryUi::getPdfDatesUrl($this->eStructure, $dates));

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
		$_SERVER['REQUEST_URI'] = $url;

		try {
			return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'getPdfDates', 'GET', $get)))->sheets;
		} finally {
			$_SERVER['REQUEST_URI'] = $requestUri;
		}

	}

	/** @return array<string, array<string, float>> La quantité de chaque client, par produit */
	private function readItems(\Collection $ccItem): array {

		$items = [];

		foreach($ccItem as $cItem) {
			foreach($cItem as $eItem) {
				$items[$eItem['product']['name']][$eItem['customer']['firstName']] = $eItem['number'];
			}
		}

		return $items;

	}

}
?>
