<?php
namespace pass;

/**
 * Décor des tests de la page d'une date : les gestes de sa liste et de sa barre joués par leur route, la feuille et le
 * fichier lus par leur contenu, et la ligne qu'une livraison y a.
 */
abstract class DeliveryDateFixtureTest extends PassFixtureTest {

	// La date de la page
	const DATE = '2026-12-10';

	/**
	 * Ce que la page de la date prépare, ce que sa vue en rend, et le titre qu'elle pose dans le gabarit.
	 *
	 * @return array{0: \stdClass, 1: string, 2: string}
	 */
	protected function renderDate(string $date): array {

		[$data, $html, $template] = $this->renderView('pass/delivery', '/ferme/{id}/abonnements/livraisons/{date}', [
			'id' => (string)$this->eStructure['id'],
			'structure' => (string)$this->eStructure['id'],
			'date' => $date,
		]);

		return [$data, $html, $template->mainTitle];

	}

	// La ligne de la page qui porte la case de la livraison, NULL quand la page ne la montre pas
	protected function getRow(string $html, Delivery $eDelivery): ?string {

		return array_find(
			// La barre de sélection, qui suit la dernière ligne, a ses propres routes
			array_slice(explode('<div class="util-table-row util-table-row-open', explode('id="batch-pass-delivery"', $html)[0]), 1),
			fn(string $row) => preg_match('/name="batch\[\]"[^>]* value="'.$eDelivery['id'].'"/', $row) === 1
		);

	}

	// La case de la ligne ne se coche pas : la barre ne la prend dans aucun de ses gestes
	protected function isCheckboxDisabled(string $row): bool {
		return (preg_match('/<input [^>]*disabled="disabled"[^>]* name="batch\[\]"/', $row) === 1);
	}

	protected function runDone(array $ids): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateDeliveredCollection', 'POST', $this->getPosted($ids)));
	}

	protected function runUndo(array $ids): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateConfirmedCollection', 'POST', $this->getPosted($ids)));
	}

	protected function runCsv(array $ids): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', 'csv', 'GET', $this->getInput($ids)));
	}

	protected function runPdf(array $ids): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', 'pdf', 'GET', $this->getInput($ids)));
	}

	// La route distante lue sur l'adresse que signe la route `pdf`, comme Puppeteer la lit
	protected function runRemote(array $ids): \Action {

		$url = \Lime::signRemote('selling', DeliveryUi::getPdfUrl($this->eStructure, static::DATE, $ids));

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
		$_SERVER['REQUEST_URI'] = $url;

		try {
			return $this->runOpen(fn() => $this->runPage('pass/delivery', 'getPdf', 'GET', $get));
		} finally {
			$_SERVER['REQUEST_URI'] = $requestUri;
		}

	}

	protected function getRemoteData(array $ids): \stdClass {
		return $this->getViewData($this->runRemote($ids));
	}

	protected function getInput(array $ids): array {

		return [
			'structure' => (string)$this->eStructure['id'],
			'date' => static::DATE,
			'ids' => array_map(strval(...), $ids),
		];

	}

	// `array_column()` ne lit pas un élément, et rendrait une liste vide
	protected function getListIds(array $deliveries): array {
		return array_map(fn(Delivery $e) => $e['id'], $deliveries);
	}

	// Ce qu'envoie un état choisi pour des livraisons de la date
	protected function getPosted(array $ids): array {
		return ['structure' => (string)$this->eStructure['id'], 'deliveries' => [static::DATE => DeliveryLib::encodeIds($ids)]];
	}

	// Les clients des lignes du fichier, une ligne par produit, dans l'ordre du fichier
	protected function getCsvCustomers(array $ids): array {

		$action = $this->runCsv($ids);

		$this->assertTrue($action instanceof \CsvAction, get_class($action));

		$lines = array_slice(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), 1);

		return array_values(array_unique(array_map(fn(array $line) => trim($line[1].' '.$line[2]), $lines)));

	}

	protected function assertSelectionRefused(\Action $action, string $message): void {

		$this->assertTrue($action instanceof \FailAction, $message.' : '.get_class($action));

		if($action instanceof \FailAction) {
			$this->assertTrue($action->getFailWatch()->has('Delivery::selection'), $message.' : '.json_encode($action->getFailWatch()->get()));
		}

	}

	// Un identifiant qu'aucune livraison de la structure ne porte
	protected function getIdAbsent(): int {
		return (int)Delivery::model()->getValue(new \Sql('MAX(id)', 'int')) + 1000;
	}

	protected function getStatus(Delivery $eDelivery): string {
		return DeliveryLib::getById($eDelivery['id'])['status'];
	}

	protected function getDeliveryIds(\Collection $ccDelivery): array {

		$ids = [];

		foreach($ccDelivery as $cDelivery) {
			foreach($cDelivery as $eDelivery) {
				$ids[] = $eDelivery['id'];
			}
		}

		sort($ids);

		return $ids;

	}

	// La livraison de l'abonnement à cette date, relue en base
	protected function getDeliveryAt(Pass $ePass, string $date): Delivery {

		$cDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['date'] === $date);

		$this->assertDecorPresent($cDelivery->count() === 1, 'une livraison de l\'abonnement le '.$date);

		return $cDelivery->first();

	}

	/**
	 * Si le menu de la ligne, et le glissé du téléphone, mènent au panneau « Repasser à Confirmé » de cette livraison.
	 *
	 * @return array{0: bool, 1: bool}
	 */
	protected function describeUndo(Delivery $eDelivery, string $date): array {

		$row = $this->getRow($this->renderDate($date)[1], $eDelivery);

		$this->assertDecorPresent($row !== NULL, 'la livraison '.$eDelivery['id'].' est sur la page');

		$document = self::parseRendered((string)$row);
		$gesture = ' a[data-ajax="/pass/delivery:undoCollection"][data-ajax-body*=\'"'.$eDelivery['id'].'"\']';

		return [
			$document->querySelector('.util-table-stack-answer'.$gesture) !== NULL,
			$document->querySelector('.util-list-swipe'.$gesture) !== NULL,
		];

	}

	// La raison que la fiche donne du refus, sur la ligne de la livraison, ou dans le panneau quand « Corriger » y mène encore
	protected function readUndoRefusal(Delivery $eDelivery): ?string {

		$rows = implode('', $this->getRecordRows($this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$eDelivery['pass']['id']])[1], 'deliveries'));

		return str_contains($rows, 'href="'.DeliveryUi::urlCorrect($eDelivery).'"') ? $this->readUndoPanel($eDelivery)[2] : self::readGestureRefusal($rows, s("Corriger"));

	}

	/**
	 * Le bloc de la livraison dans « Corriger une livraison » : s'il corrige sa date, s'il la remet à livrer, et la raison
	 * écrite au-dessus de « Remettre à livrer » éteint.
	 *
	 * @return array{0: bool, 1: bool, 2: ?string}
	 */
	protected function readUndoPanel(Delivery $eDelivery): array {

		$html = $this->renderPanel('pass/delivery', 'correct', ['id' => (string)$eDelivery['id']]);

		preg_match('/data-delivery="'.$eDelivery['id'].'"[^>]*>(.*?)(?=data-delivery="|$)/s', $html, $block);

		return [
			str_contains($block[1] ?? '', 'data-ajax-submit="/pass/delivery:doUpdateDate"'),
			str_contains($block[1] ?? '', 'data-ajax-submit="/pass/delivery:doUndo"'),
			self::readGestureRefusal($block[1] ?? '', s("Remettre à livrer")),
		];

	}

	// La raison écrite au-dessus d'un geste éteint, NULL quand le geste ne l'est pas
	protected static function readGestureRefusal(string $html, string $gesture): ?string {
		return preg_match('/>([^<>]+)<\/div><a class="[^"]* disabled">'.preg_quote($gesture, '/').'<\/a>/', $html, $refusal) === 1 ? $refusal[1] : NULL;
	}

	// Comme `DeliverySheetTest::createCustomer()` : un client neuf de la structure, que la souscription relit
	protected function createCustomer(string $firstName, string $lastName): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => $firstName,
			'lastName' => $lastName,
			'email' => 'pass-delivery-date-ai-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

}
?>
