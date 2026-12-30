<?php
namespace pass;

require_once __DIR__.'/StatusMessageFixture.php';

/**
 * « Livré » sur des dates entières, depuis la barre de l'onglet « Livraisons » (`doUpdateDeliveredCollection`) :
 *
 * - le geste livre les livraisons que portait la case de chaque date, de la plus ancienne date à la plus récente, chacune à sa
 *   date ;
 * - une livraison décalée ou livrée ailleurs depuis l'ouverture de la page s'écarte et se compte, une arrivée depuis n'est pas
 *   touchée, et un second envoi n'écrit rien ;
 * - une date à venir, ou un client désactivé dont la vente reste à créer, refuse le geste entier avant la première écriture ;
 * - une livraison d'une autre structure ou d'une autre date s'écarte sans être écrite ;
 * - un compte qui n'écrit pas les ventes, une structure fermée au package ou sans informations légales n'écrit rien ;
 * - la barre compte ce que chaque état touche, pose la question sur le même nombre et envoie ce que la route lit (`PassDate`,
 *   joué sous node).
 *
 * Les autres états sont dans `DeliverySaleStatus`, les pastilles dans `DeliveryStatusMenu`, l'exercice clos dans `ClosedYear`, et
 * une livraison qui change pendant le geste dans `DeliveryStatusSimultaneous`.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, à une offre qui livre les 3, 10, 17 et 24 décembre, puis l'horloge
 * passe au vendredi 18.
 *
 * Lancement : dev/test package=pass file=DeliveryDoneDates
 */
class DeliveryDoneDatesTest extends DeliveryDateFixtureTest {

	use StatusMessageFixture;

	const SUBSCRIBED = '2026-11-29';
	const TODAY = '2026-12-18';

	const DUE = ['2026-12-03', '2026-12-10', '2026-12-17'];
	const FUTURE = '2026-12-24';

	/** Deux abonnés, une date cochée sur trois. */
	public function testOneDate(): void {

		$ePass = $this->subscribeDates('Rose');
		$ePassOther = $this->subscribeDates('Luc');

		$action = $this->runDates([self::DATE => $this->readDue($this->renderDates())[self::DATE]]);

		$this->assertEquals(2, $this->getViewData($action)->done, 'les deux de la date');

		$expected = [Delivery::PLANNED, Delivery::DONE, Delivery::PLANNED, Delivery::PLANNED];
		$this->assertEquals([$expected, $expected], [$this->readStatuses($ePass), $this->readStatuses($ePassOther)], 'et aucune d\'une autre date');

		$this->assertMessage('Les 2 livraisons du jeudi 10 décembre sont marquées livrées.', [self::DATE], $action);

	}

	/** Les trois dates, envoyées de la dernière à la première : les ventes naissent dans l'ordre des dates. */
	public function testSeveralDates(): void {

		$ePass = $this->subscribeDates('Rose');

		$action = $this->runDates(array_reverse($this->readDue($this->renderDates())));

		$this->assertEquals([Delivery::DONE, Delivery::DONE, Delivery::DONE, Delivery::PLANNED], $this->readStatuses($ePass), 'les trois, sans celle à venir');

		$sales = [];

		foreach(self::DUE as $date) {
			$eSale = \selling\SaleLib::getById($this->getDeliveryAt($ePass, $date)['sale']['id']);
			$sales[$eSale['id']] = $eSale['deliveredAt'];
		}

		ksort($sales);

		$this->assertEquals(self::DUE, array_values($sales), 'chaque vente livrée à sa date, de la plus ancienne à la plus récente');

		$this->assertMessage('Les 3 livraisons des 3 décembre, 10 décembre et 17 décembre sont marquées livrées.', self::DUE, $action);

	}

	/** Un seul abonné, une seule date : le message ne compte pas. */
	public function testOneDelivery(): void {

		$this->subscribeDates('Rose');

		$this->assertMessage(
			'La livraison du jeudi 10 décembre est marquée livrée.',
			[self::DATE],
			$this->runDates([self::DATE => $this->readDue($this->renderDates())[self::DATE]])
		);

	}

	/**
	 * La page ouverte sur les trois dates, avec Rose et Luc. Ensuite celle de Rose du 3 est livrée, celle de Luc du 10 décalée au
	 * 14 janvier, et Ana s'abonne aux trois dates.
	 */
	public function testChangedSinceOpened(): void {

		$ePass = $this->subscribeDates('Rose');
		$ePassOther = $this->subscribeDates('Luc');

		$deliveries = $this->readDue($this->renderDates());

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::DUE[0])), 'décor : Rose livrée le 3');

		$eDelivery = $this->getDeliveryAt($ePassOther, self::DATE);
		$eDelivery['date'] = '2027-01-14';
		$this->assertTrue(DeliveryLib::move($eDelivery), 'décor : celle de Luc décalée');

		$ePassNew = $this->subscribeDates('Ana');

		$this->assertMessage('Les 4 livraisons des 3 décembre, 10 décembre et 17 décembre sont marquées livrées. 2 livraisons ont changé entre-temps et n\'ont pas été modifiées.', self::DUE, $this->runDates($deliveries));
		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), $this->readStatuses($ePassNew), 'Ana, arrivée depuis, n\'est pas touchée');
		$this->assertEquals(Delivery::PLANNED, $this->getStatus($eDelivery), 'celle de Luc reste à livrer, à sa nouvelle date');

		$sales = \selling\Sale::model()->whereStructure($this->eStructure)->count();

		$this->assertMessage('6 livraisons ont changé entre-temps et n\'ont pas été modifiées.', [], $this->runDates($deliveries));
		$this->assertEquals($sales, \selling\Sale::model()->whereStructure($this->eStructure)->count(), 'le même envoi une seconde fois ne crée aucune vente');

	}

	/** Celle du 10, seule cochée, décalée depuis : le message ne dit que cela. */
	public function testNothingLeft(): void {

		$eDelivery = $this->getDeliveryAt($this->subscribeDates('Rose'), self::DATE);
		$deliveries = $this->readDue($this->renderDates());

		$eDelivery['date'] = '2027-01-14';
		$this->assertTrue(DeliveryLib::move($eDelivery), 'décor : décalée');

		$this->assertMessage('Une livraison a changé entre-temps et n\'a pas été modifiée.', [], $this->runDates([self::DATE => $deliveries[self::DATE]]));

	}

	/** Le 24, à venir, ajouté à la main entre deux dates passées, avec sa livraison. */
	public function testFutureRefused(): void {

		$ePass = $this->subscribeDates('Rose');

		$deliveries = $this->readDue($this->renderDates());
		$deliveries = [
			self::DUE[0] => $deliveries[self::DUE[0]],
			self::FUTURE => DeliveryLib::encodeIds([$this->getDeliveryAt($ePass, self::FUTURE)['id']]),
			self::DUE[1] => $deliveries[self::DUE[1]],
		];

		$this->assertEquals([\FailAction::class, ['Delivery::future']], $this->describeAction($this->runDates($deliveries)), 'le refus dit que la date est à venir');
		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), $this->readStatuses($ePass), 'rien n\'est écrit, sur aucune date');

		$this->setClock(self::FUTURE);

		$this->assertEquals(3, $this->getViewData($this->runDates($deliveries))->done, 'témoin : le jour venu, le même envoi passe');

	}

	/** L'offre de Rose a fermé le 3 et le 10, où ses livraisons sont restées. Luc, d'une autre offre, attend celle du 10. */
	public function testLeftOnClosedDate(): void {

		$ePass = $this->subscribeDates('Rose');
		$ePassOther = $this->subscribeDates('Luc', [self::DATE]);

		// Écrit sans DeliveryLib::closeDate(), qui reporterait les livraisons
		Offer::model()->update($ePass['offer'], ['closedDates' => [self::DUE[0], self::DATE]]);

		$deliveries = $this->readDue($this->renderDates());

		$this->assertEquals([self::DATE, self::DUE[2]], array_keys($deliveries), 'rien à livrer le 3, où il ne reste qu\'à décaler');

		$this->assertEquals(1, $this->getViewData($this->runDates([self::DATE => $deliveries[self::DATE]]))->done, 'celle de Luc');
		$this->assertEquals(
			[Delivery::PLANNED, Delivery::DONE],
			[$this->getStatus($this->getDeliveryAt($ePass, self::DATE)), $this->getStatus($this->getDeliveryAt($ePassOther, self::DATE))],
			'celle de Rose reste à décaler'
		);

	}

	/** Luc est livré le 10 par une autre structure, Rose le 3 et le 10 par celle de la page. */
	public function testForeignDeliverySkipped(): void {

		$ePass = $this->subscribeDates('Rose', [self::DUE[0], self::DATE]);
		$ePassOther = $this->subscribeDates('Luc', [self::DATE]);

		$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		// Sans PassLib : un abonnement ne change pas de structure, et le créer là-bas demanderait d'ouvrir sa base
		Pass::model()->update($ePassOther, ['structure' => $eStructureOther]);
		Delivery::model()->wherePass($ePassOther)->update(['structure' => $eStructureOther]);

		$eDeliveryFirst = $this->getDeliveryAt($ePass, self::DUE[0]);
		$eDeliverySecond = $this->getDeliveryAt($ePass, self::DATE);
		$eDeliveryOther = $this->getDeliveryAt($ePassOther, self::DATE);

		// La sienne du 10, celle de l'autre structure, et la sienne du 3 sous la mauvaise date
		$data = $this->getViewData($this->runDates([self::DATE => DeliveryLib::encodeIds([$eDeliveryFirst['id'], $eDeliverySecond['id'], $eDeliveryOther['id']])]));

		$this->assertEquals([1, 2], [$data->done, $data->skipped], 'une écrite, deux écartées');
		$this->assertEquals([Delivery::PLANNED, Delivery::DONE, Delivery::PLANNED], [$this->getStatus($eDeliveryFirst), $this->getStatus($eDeliverySecond), $this->getStatus($eDeliveryOther)], 'la sienne du 10 seule');

	}

	/**
	 * Ana n'est livrée que le 10, entre les deux dates de Rose, et Luc que le 17, sa vente créée d'avance. Leurs fiches sont
	 * désactivées : la vente d'Ana ne peut plus naître, celle de Luc existe.
	 */
	public function testInactiveCustomerRefused(): void {

		$ePass = $this->subscribeDates('Rose', [self::DUE[0], self::DUE[2]]);
		$ePassInactive = $this->subscribeDates('Ana', [self::DATE]);
		$ePassSold = $this->subscribeDates('Luc', [self::DUE[2]]);

		$this->assertEquals(2, DeliveryLib::createSales($this->eStructure, self::DUE[2]), 'décor : les ventes du 17');

		foreach([$ePassInactive, $ePassSold] as $ePassDisabled) {
			$eCustomer = \selling\CustomerLib::getById($ePassDisabled['customer']['id']);
			$eCustomer['status'] = \selling\Customer::INACTIVE;
			\selling\CustomerLib::update($eCustomer, ['status']);
		}

		$deliveries = $this->readDue($this->renderDates());
		$this->assertEquals(self::DUE, array_keys($deliveries), 'décor : trois dates à cocher');

		$name = \selling\CustomerLib::getById($ePassInactive['customer']['id'])->getName();

		$this->assertEquals(
			[['Delivery::customerInactive.date', 'La fiche d\''.$name.' est désactivée. Réactivez-la, ou décochez le jeudi 10 décembre.']],
			$this->readPanelRefusal($this->runDates($deliveries)),
			'le refus nomme Ana et le 10'
		);

		$this->assertEquals(
			[[Delivery::PLANNED, Delivery::PLANNED], [Delivery::PLANNED], [Delivery::PLANNED]],
			[$this->readStatuses($ePass), $this->readStatuses($ePassInactive), $this->readStatuses($ePassSold)],
			'rien n\'est écrit, pas même le 3 qui passerait avant'
		);

		unset($deliveries[self::DATE]);

		$this->assertEquals(3, $this->getViewData($this->runDates($deliveries))->done, 'témoin : le 10 décoché, les autres passent, Luc compris');

	}

	/** Un lecteur est refusé sur son droit, que sa liste soit lisible ou non. */
	public function testReaderRefused(): void {

		$ePass = $this->subscribeDates('Rose');
		$deliveries = $this->readDue($this->renderDates());

		$this->runAsReader(function() use($deliveries) {

			foreach(['la bonne liste' => $deliveries, 'une liste illisible' => [self::DATE => 'illisible']] as $case => $posted) {
				$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->runDates($posted)), $case);
			}

		});

		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), $this->readStatuses($ePass), 'rien n\'est écrit');
		$this->assertEquals(3, $this->getViewData($this->runDates($deliveries))->done, 'témoin : le même envoi passe pour qui écrit les ventes');

	}

	public function testLegalInfoRequired(): void {

		$ePass = $this->subscribeDates('Rose');
		$deliveries = $this->readDue($this->renderDates());

		$values = $this->eStructure->extracts(['legalName', 'legalCity', 'siret']);

		foreach($values as $property => $value) {

			\structure\Structure::model()->update($this->eStructure, [$property => NULL]);

			$this->assertEquals([\FailAction::class, ['Structure::notLegal']], $this->describeAction($this->runDates($deliveries)), 'sans '.$property);

			\structure\Structure::model()->update($this->eStructure, [$property => $value]);

		}

		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), $this->readStatuses($ePass), 'rien n\'est écrit');
		$this->assertEquals(3, $this->getViewData($this->runDates($deliveries))->done, 'témoin : complètes, le même envoi passe');

	}

	/** La structure du décor n'est ouverte au package que dans `runOpen()`. */
	public function testClosedPackageRefused(): void {

		$ePass = $this->subscribeDates('Rose');
		$deliveries = $this->readDue($this->renderDates());

		$action = $this->runPage('pass/delivery', 'doUpdateDeliveredCollection', 'POST', ['structure' => (string)$this->eStructure['id'], 'origin' => 'dates', 'deliveries' => $deliveries]);

		$this->assertEquals([\NotExistsAction::class], $this->describeAction($action), 'la route n\'existe pas');
		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), $this->readStatuses($ePass), 'rien n\'est écrit');
		$this->assertEquals(3, $this->getViewData($this->runDates($deliveries))->done, 'témoin : ouverte, le même envoi passe');

	}

	/**
	 * Rose sur les quatre dates, et Luc le 10, sa livraison préparée, la seule qui ait sa vente. Les cases et le menu sont ceux de
	 * la page.
	 */
	public function testSelection(): void {

		$this->subscribeDates('Rose');
		$eDelivery = $this->getDeliveryAt($this->subscribeDates('Luc', [self::DATE]), self::DATE);
		$this->assertTrue(DeliveryLib::updateSaleStatus($eDelivery, \selling\Sale::PREPARED), 'décor : celle de Luc préparée');

		$html = $this->renderDates();

		foreach([
			'une date, une livraison' => [[self::DUE[0]], [
				'confirmed' => ['0', ''],
				'prepared' => ['1', 'Passer la livraison du jeudi 3 décembre à Préparé et créer sa vente ?'],
				'delivered' => ['1', 'Marquer la livraison du jeudi 3 décembre comme livrée ?'],
			]],
			'une date, deux états' => [[self::DATE], [
				'confirmed' => ['1', 'Repasser la livraison du jeudi 10 décembre à Confirmé ?'],
				'prepared' => ['1', 'Passer la livraison du jeudi 10 décembre à Préparé et créer sa vente ?'],
				'delivered' => ['2', 'Marquer les 2 livraisons du jeudi 10 décembre comme livrées ?'],
			]],
			'les quatre dates, dont une à venir' => [[...self::DUE, self::FUTURE], [
				'confirmed' => ['1', 'Repasser la livraison du jeudi 10 décembre à Confirmé ?'],
				'prepared' => ['4', 'Passer les 4 livraisons de 4 dates à Préparé et créer 4 ventes ?'],
				'delivered' => ['4', 'Marquer les 4 livraisons de 3 dates comme livrées ?'],
			]],
		] as $case => [$dates, $expected]) {

			$sent = $this->selectDates($html, $dates);

			if($sent === NULL) {
				return;
			}

			$this->assertEquals($expected, array_map(fn(array $entry) => [$entry['count'], self::getMessageText($entry['confirm'])], $sent['entries']), $case);

		}

		$this->assertEquals('prepared', $this->findRendered($html, '#batch-pass-date a[data-status="confirmed"]')->getAttribute('post-from'), 'Confirmé ne part que des préparées');
		$this->assertEquals(implode(',', [...self::DUE, self::FUTURE]), $sent['dates'], 'la synthèse et la feuille prennent les quatre dates');

		// L'envoi de `ajax.js`, lu comme PHP le lit
		parse_str(implode('&', array_map(fn(array $field) => urlencode($field[0]).'='.urlencode($field[1]), json_decode($sent['entries']['delivered']['body'], TRUE))), $posted);

		$this->assertEquals(['deliveries'], array_keys($posted), 'l\'envoi ne porte que les livraisons');

		$data = $this->getViewData($this->runDates($posted['deliveries']));
		$this->assertEquals([4, 0], [$data->done, $data->skipped], 'la route accepte ce que la barre envoie');

	}

	public function testInvalidInput(): void {

		$ePass = $this->subscribeDates('Rose');

		$deliveries = $this->readDue($this->renderDates());

		$cases = [
			'aucune date' => [],
			'un texte' => $deliveries[self::DATE],
			'une clé qui n\'est pas une date' => $deliveries + ['toutes' => $deliveries[self::DATE]],
			'un rang' => array_values($deliveries),
			'un jour qui n\'existe pas' => $deliveries + ['2026-11-31' => $deliveries[self::DATE]],
			'une liste' => [self::DATE => [$deliveries[self::DATE]]],
			'une valeur vide' => [self::DATE => ''],
			'un texte pour liste' => [self::DATE => 'toutes'],
			'un écart nul' => [self::DATE => '12,0'],
			'un négatif' => [self::DATE => '-12'],
		];

		foreach($cases as $case => $posted) {
			$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->runDates($posted)), $case);
		}

		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), $this->readStatuses($ePass), 'rien n\'est écrit');

	}

	// Un client neuf, abonné à une offre neuve qui livre à ces dates
	private function subscribeDates(string $firstName, array $dates = [...self::DUE, self::FUTURE]): Pass {

		$this->setClock(self::SUBSCRIBED);

		$eCustomer = $this->createCustomer($firstName, 'Des dates');
		$ePass = $this->subscribe($this->createOffer(['name' => 'Panier '.$firstName, 'deliveries' => count($dates), 'frequency' => NULL, 'weekday' => NULL, 'dates' => $dates]), [], $eCustomer);

		$this->setClock(self::TODAY);

		return $ePass;

	}

	private function renderDates(): string {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'deliveries'])[1];
	}

	/**
	 * Les dates de l'onglet qui se livrent, chacune avec les livraisons à faire que sa case porte.
	 *
	 * @return array<string, string>
	 */
	private function readDue(string $html): array {

		$deliveries = [];

		foreach(self::parseRendered($html)->querySelectorAll('.pass-dates [name="batch[]"][data-batch~="accept-delivered"]') as $field) {
			$deliveries[$field->getAttribute('value')] = implode(';', array_filter([$field->getAttribute('data-confirmed-ids'), $field->getAttribute('data-prepared-ids')]));
		}

		return $deliveries;

	}

	private function runDates(array|string $deliveries): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateDeliveredCollection', 'POST', ['structure' => (string)$this->eStructure['id'], 'origin' => 'dates', 'deliveries' => $deliveries]));
	}

	// L'état des livraisons de l'abonnement, dans l'ordre de leurs dates
	private function readStatuses(Pass $ePass): array {
		return $this->getDeliveries($ePass)->sort(['date' => SORT_ASC])->makeArray(fn(Delivery $e) => $e['status']);
	}

	/**
	 * Coche ces dates dans la page rendue, par `batch.js` et `pass.js` sous node. Rend de chaque état de la barre son compteur, ce
	 * qu'il demande et ce qu'il enverrait, puis les dates de la synthèse. Un sélecteur que le document simulé ne connait pas
	 * lève.
	 *
	 * @return array{entries: array<string, array{count: string, confirm: string, body: ?string}>, dates: string}|null NULL quand le script ne se joue pas
	 */
	private function selectDates(string $html, array $dates): ?array {

		$getAttributes = fn(\Dom\Element $element) => array_column(array_map(fn(\Dom\Attr $attribute) => [$attribute->name, $attribute->value], iterator_to_array($element->attributes, FALSE)), 1, 0);

		$document = self::parseRendered($html);
		$entries = array_map($getAttributes, iterator_to_array($document->querySelectorAll('#batch-pass-date [data-status]'), FALSE));
		$fields = array_filter(iterator_to_array($document->querySelectorAll('.pass-dates[data-batch="#batch-pass-date"] [name="batch[]"]'), FALSE), fn(\Dom\Element $field) => in_array($field->getAttribute('value'), $dates, TRUE));

		if($this->assertDecorPresent(count($entries) === 3 and count($fields) === count($dates), 'trois états dans la barre, et une case par date') === FALSE) {
			return NULL;
		}

		return $this->evalNode('
			const fs = require("fs");
			const vm = require("vm");

			const texts = '.json_encode($this->findRendered($html, '#batch-pass-date [data-texts]')->getAttribute('data-texts')).';

			const createNode = attributes => {

				const counter = {innerHTML: ""};
				const node = {value: attributes.value, attributes: attributes, counter: counter, dataset: {}, classList: {add: () => {}, remove: () => {}}};

				Object.entries(attributes).filter(([name]) => name.startsWith("data-")).forEach(([name, value]) => {
					node.dataset[name.slice(5).replace(/-([a-z])/g, (match, letter) => letter.toUpperCase())] = value;
				});

				node.matches = selector => (node.dataset.batch ?? "").split(" ").includes(selector.match(/^\[data-batch~="([^"]+)"\]$/)[1]);
				node.setAttribute = (name, value) => { attributes[name] = value; };
				node.qs = (selector, each) => { if(selector !== "[data-count]") { throw new Error(selector); } each(counter); };
				node.closest = selector => { if(selector !== "[data-texts]") { throw new Error(selector); } return {dataset: {texts: texts}}; };

				return node;

			};

			const entries = '.json_encode($entries).'.map(createNode);
			const amount = createNode({"data-url": ""});
			const sheet = createNode({});

			const selection = '.json_encode(array_map($getAttributes, array_values($fields))).'.map(createNode);
			const createList = nodes => ({length: nodes.length, forEach: each => nodes.forEach(each), [Symbol.iterator]: () => nodes[Symbol.iterator](), filter: selector => createList(nodes.filter(node => node.matches(selector)))});

			const lists = {
				"[data-batch=\"#batch-pass-date\"] [name=\"batch[]\"]:checked:not(:disabled)": selection,
				"[data-batch-test]": [],
				"#batch-pass-date [data-status]": entries,
				"#batch-pass-date [data-dates]": [sheet],
				"#batch-pass-date .batch-ids": [],
				"#batch-pass-date .batch-main .batch-item:not(.hide)": [],
			};

			const elements = {
				"#batch-pass-date": {removeHide: () => {}, style: {}},
				"#batch-pass-date .batch-group-count": {},
				"#batch-pass-date .batch-item-number": {},
				"#batch-pass-date .batch-amount": amount,
			};

			const find = (known, selector) => {

				if(selector in known === false) {
					throw new Error("Sélecteur inconnu : "+ selector);
				}

				return known[selector];

			};

			const context = vm.createContext({
				Ajax: {Query: class {}},
				document: {addEventListener: () => {}, delegateEventListener: () => {}, body: {classList: {toggle: () => {}}}},
				window: {addEventListener: () => {}},
				Lime: {getZIndex: () => 1},
				formatNumber: String,
				money: String,
				qs: (selector, each) => {

					// Aucune autre barre de sélection n\'est ouverte dans la page (`Batch.updateBody()`)
					if(selector === undefined || selector.startsWith(".batch-group-wrapper:not(")) {
						return null;
					}

					const element = find(elements, selector);

					if(each && element !== null) {
						each(element);
					}

					return element;

				},
				qsa: (selector, each) => {
					const list = createList(find(lists, selector));
					if(each) {
						list.forEach(each);
					}
					return list;
				}
			});

			vm.runInContext("String.prototype.encode = function() { return String(this); };", context);
			vm.runInContext(fs.readFileSync('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/batch.js').', "utf8"), context);
			vm.runInContext(fs.readFileSync('.json_encode(LIME_DIRECTORY.'/commercialisation/pass/static/js/pass.js').', "utf8"), context);
			vm.runInContext("PassDate.changeSelection();", context);

			process.stdout.write(JSON.stringify({
				entries: Object.fromEntries(entries.map(node => [node.dataset.status, {count: node.counter.innerHTML, confirm: node.dataset.confirm ?? "", body: node.attributes["data-ajax-body"] ?? null}])),
				dates: JSON.parse(sheet.attributes["data-ajax-query-string"])[0][1]
			}));
		');

	}

	// Le message que la réponse affiche, et les pages où il mène
	private function assertMessage(string $expected, array $dates, \Action $action): void {

		if($this->assertTrue($action instanceof \ViewAction, get_class($action)) === FALSE) {
			return;
		}

		$messages = $this->readStatusMessages($action, 'doUpdateDeliveredCollection');

		$this->assertEquals([$expected], array_map(self::getMessageText(...), $messages), 'le message');

		$urls = array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array(self::parseRendered(implode('', $messages))->querySelectorAll('a[href]'), FALSE));

		$this->assertEquals(array_map(fn(string $date) => DeliveryUi::urlDate($this->eStructure, $date), $dates), $urls, 'un lien par date, vers sa page');

	}

}
?>
