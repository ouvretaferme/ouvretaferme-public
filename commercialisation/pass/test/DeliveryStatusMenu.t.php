<?php
namespace pass;

/**
 * Les menus d'état des livraisons, lus dans les pages rendues :
 *
 * - dans l'onglet « Livraisons », une pastille par état avec son nombre, un état sans livraison n'en ayant pas, et ce que chacune
 *   propose le jour venu, la veille, sans informations légales et à qui n'écrit pas les ventes ;
 * - ce que demande et envoie la pastille d'une date, joué jusqu'à la base ;
 * - « Livré » sans menu quand aucune de ses livraisons ne repasse à Confirmé, et le panneau qui dit celles qui restent livrées ;
 * - au-delà de dix livraisons, ce panneau les compte par offre ;
 * - sur la page d'une date, le menu de chaque client, « Annulé » compris ;
 * - la fiche d'un abonnement garde « Marquer livrée » ;
 * - l'onglet lit les états en autant de requêtes pour une date que pour quatre, et dix livrées d'une date pour savoir si l'une
 *   repasse à Confirmé, toute la date seulement quand aucune ne convient.
 *
 * L'exercice clos est dans `ClosedYear`, l'écriture dans `DeliverySaleStatus`, ce qu'ouvre « Annulé » dans `DeliveryCancelDate`.
 *
 * Quatre abonnés souscrivent le dimanche 29 novembre 2026 à une offre qui livre chaque jeudi à partir du 10 décembre. L'horloge
 * passe au 10.
 *
 * Lancement : dev/test package=pass file=DeliveryStatusMenu
 */
class DeliveryStatusMenuTest extends DeliveryDateFixtureTest {

	const SUBSCRIBED = '2026-11-29';
	const EVE = '2026-12-09';
	const NEXT = '2026-12-17';

	/** Deux confirmées, une préparée et une livrée le 10 ; quatre confirmées le 17. */
	public function testDates(): void {

		$deliveries = $this->subscribeFour();

		$today = s("Aujourd'hui");
		$date = $this->getShortDate(self::DATE);

		$states = $this->readDateStates($this->renderDates());

		$this->assertEquals([[['Confirmé · 4', ['Préparé', 'Livré', 'Annulé']]], [['Confirmé · 4', ['Préparé', 'Annulé']]]], [$states[$today] ?? NULL, $states[$this->getShortDate(self::NEXT)] ?? NULL], 'un seul état, le jour venu puis avant');

		$this->assertTrue(DeliveryLib::updateSaleStatus($deliveries[1], \selling\Sale::PREPARED), 'décor : une préparée');
		$this->assertTrue(DeliveryLib::done($deliveries[2]), 'décor : une livrée');

		$this->assertEquals([
			['Confirmé · 2', ['Préparé', 'Livré', 'Annulé']],
			['Préparé · 1', ['Livré', 'Confirmé', 'Annulé']],
			['Livré · 1', ['Confirmé']],
		], $this->readDateStates($this->renderDates())[$today] ?? NULL, 'les trois états');

		$this->setClock(self::EVE);

		$this->assertEquals([
			['Confirmé · 2', ['Préparé', 'Annulé']],
			['Préparé · 1', ['Confirmé', 'Annulé']],
			['Livré · 1', ['Confirmé']],
		], $this->readDateStates($this->renderDates())[$date] ?? NULL, 'la veille, Livré n\'est pas proposé');

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(function() use($date) {

			$html = $this->renderDates();

			$this->assertEquals([['Confirmé · 2', NULL], ['Préparé · 1', NULL], ['Livré · 1', NULL]], $this->readDateStates($html)[$date] ?? NULL, 'un compte qui lit sans écrire a les nombres, sans menu');

			$document = self::parseRendered($html);

			$this->assertEquals([1, 0, 0, 0], [
				$document->querySelectorAll('#batch-pass-date .batch-amount')->length,
				$document->querySelectorAll('#batch-pass-date [data-status]')->length,
				$document->querySelectorAll('#batch-pass-date [data-dates]')->length,
				$document->querySelectorAll('[data-confirmed-ids]')->length,
			], 'sa barre n\'a que la synthèse, et sa page aucune liste de livraisons');

		});

	}

	/** Chaque entrée de la pastille « Confirmé · 4 » demande, puis envoie, ce que la page porte. */
	public function testDateEntries(): void {

		$deliveries = $this->subscribeFour();

		$this->assertEquals(4, DeliveryLib::createSales($this->eStructure, self::NEXT), 'décor : les ventes du 17');

		$html = $this->renderDates();

		$this->assertEquals([
			'Passer les 4 livraisons du jeudi 10 décembre à Préparé et créer 4 ventes ?',
			'Marquer les 4 livraisons du jeudi 10 décembre comme livrées ?',
			'Passer les 4 livraisons du jeudi 17 décembre à Préparé ?',
		], array_map(fn(\Dom\Element $entry) => $entry->getAttribute('data-confirm'), [
			$this->getEntry($html, 'doUpdatePreparedCollection', self::DATE),
			$this->getEntry($html, 'doUpdateDeliveredCollection', self::DATE),
			$this->getEntry($html, 'doUpdatePreparedCollection', self::NEXT),
		]), 'le nombre de livraisons, et celui des ventes qui manquent');

		$this->assertEquals(4, $this->getViewData($this->click($this->getEntry($html, 'doUpdatePreparedCollection', self::DATE)))->done, 'les quatre préparées');
		$this->assertEquals(4, $this->getViewData($this->click($this->getEntry($this->renderDates(), 'doUpdateDeliveredCollection', self::DATE)))->done, 'puis livrées depuis Préparé');
		$this->assertEquals(array_fill(0, 4, Delivery::DONE), array_map($this->getStatus(...), $deliveries), 'en base aussi');
		$this->assertEquals(array_fill(0, 4, Delivery::PLANNED), array_map(fn(Delivery $e) => $this->getStatus($this->getDeliveryAt($e['pass'], self::NEXT)), $deliveries), 'celles du 17 n\'ont pas bougé');

	}

	/** Une livrée seule de son abonnement, renouvelé depuis : elle ne repasse pas, et la date garde une livraison à faire. */
	public function testDeliveredWithoutMenu(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer(['name' => 'Panier d\'essai', 'deliveries' => 1, 'weekday' => 4]);
		$eCustomer = $this->createCustomer('Inès', 'Morel');

		$eDeliveryRenewed = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $eCustomer), self::DATE);
		$eDelivery = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Luc', 'Morel')), self::DATE);
		$this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Zoé', 'Morel'));

		$this->setClock(self::DATE);

		$this->assertTrue(DeliveryLib::done($eDeliveryRenewed), 'décor : livrée');
		$this->subscribe($eOffer, ['startAt' => '2026-12-24'], $eCustomer);

		$read = fn(): array => $this->readDateStates($this->renderDates())[s("Aujourd'hui")][1] ?? [];

		$this->assertEquals(['Livré · 1', NULL], $read(), 'aucune ne repasse : pas de menu');

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : une seconde livrée, qui repasse');
		$this->assertEquals(['Livré · 2', ['Confirmé']], $read(), 'une seule suffit');

		$text = $this->openUndoPanel();

		$this->assertTrue(str_contains($text, 'Livraison Luc MOREL , Panier d\'essai'), 'le panneau nomme celle qui repasse : '.$text);
		$this->assertTrue(str_contains($text, 'Reste livrée Inès MOREL , Panier d\'essai Abonnement renouvelé'), 'et celle qui reste livrée, avec sa raison : '.$text);

	}

	/** Onze livraisons, une de plus que ce que le panneau nomme, et une douzième à livrer qui garde la date dans la liste. */
	public function testUndoCountedByOffer(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4]);
		$deliveries = [];

		for($position = 1; $position <= PassSetting::UNDO_NAMED + 2; $position++) {
			$deliveries[] = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Client', 'Numéro '.$position)), self::DATE);
		}

		$this->setClock(self::DATE);

		$this->assertEquals(PassSetting::UNDO_NAMED + 1, $this->getViewData($this->runDone($this->getListIds(array_slice($deliveries, 1))))->done, 'décor : onze livrées');

		$text = $this->openUndoPanel();

		$this->assertTrue(str_contains($text, 'Livraisons 11 Panier du jeudi'), 'comptées par offre : '.$text);
		$this->assertFalse(str_contains($text, 'Client NUMÉRO'), 'sans nommer les clients');

	}

	/** Sans informations légales, « Livré » mène au formulaire aux quatre endroits, et les autres états restent ouverts. */
	public function testWithoutLegalInfo(): void {

		$deliveries = $this->subscribeFour();

		$count = fn(string $selector): array => array_map(
			fn(string $html) => self::parseRendered($html)->querySelectorAll($selector)->length,
			[$this->renderDates(), $this->renderDate(self::DATE)[1]]
		);

		$legal = 'a.dropdown-item[href="/structure/structure:updateLegal?id='.$this->eStructure['id'].'"]';
		$done = 'a[data-ajax="/pass/delivery:doUpdateDeliveredCollection"]';

		$this->assertEquals([[0, 0], [2, 5]], [$count($legal), $count($done)], 'témoin : la pastille et la barre de l\'onglet, puis quatre clients et la barre de la date');

		\structure\Structure::model()->update($this->eStructure, ['siret' => NULL]);

		$this->assertEquals([[2, 5], [0, 0]], [$count($legal), $count($done)], 'les mêmes mènent au formulaire');

		$ids = [$deliveries[0]['id']];

		$this->assertEquals([\FailAction::class, ['Structure::notLegal']], $this->describeAction($this->runDone($ids)), 'l\'envoi est refusé');
		$this->assertEquals(1, $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdatePreparedCollection', 'POST', $this->getPosted($ids))))->done, 'Préparé passe');

	}

	public function testDatePage(): void {

		$deliveries = $this->subscribeFour();

		$this->assertTrue(DeliveryLib::updateSaleStatus($deliveries[1], \selling\Sale::PREPARED), 'décor : une préparée');
		$this->assertTrue(DeliveryLib::done($deliveries[2]), 'décor : une livrée');

		$read = function() use($deliveries): array {

			$html = $this->renderDate(self::DATE)[1];

			return array_map(function(Delivery $eDelivery) use($html): array {

				$cell = self::parseRendered((string)$this->getRow($html, $eDelivery))->querySelector('.util-table-stack-answer');

				return [
					trim(self::readRendered($cell->querySelector('.btn-badge')->innerHTML)),
					array_map(fn(\Dom\Element $entry) => trim(self::readRendered($entry->innerHTML)), iterator_to_array($cell->querySelectorAll('.dropdown-list a'), FALSE))
				];

			}, array_slice($deliveries, 0, 3));

		};

		$this->assertEquals([
			['Confirmé', ['Livré', 'Préparé', 'Annulé']],
			['Préparé', ['Livré', 'Confirmé', 'Annulé']],
			['Livré', ['Confirmé']],
		], $read(), 'le jour venu');

		$record = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$deliveries[0]['pass']['id']])[1];

		$this->assertEquals([TRUE, FALSE], [str_contains($record, s("Marquer livrée")), str_contains($record, 'doUpdatePreparedCollection')], 'la fiche garde « Marquer livrée », sans menu d\'état');

		$this->setClock(self::EVE);

		$this->assertEquals([
			['Confirmé', ['Préparé', 'Annulé']],
			['Préparé', ['Confirmé', 'Annulé']],
			['Livré', ['Confirmé']],
		], $read(), 'la veille');

	}

	/** Douze livrées le 10, douze le 17 : toutes repassent, puis seulement les deux plus anciennes du 10, puis aucune. */
	public function testUndoableRead(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4]);
		$passes = [];

		for($position = 1; $position <= PassSetting::UNDO_SAMPLE + 2; $position++) {
			$passes[] = $this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Client', 'Numéro '.$position));
		}

		$this->setClock(self::NEXT);

		// Sans DeliveryLib::done(), que vingt-quatre ventes allongeraient : la lecture ne regarde que l'état de la livraison
		Delivery::model()
			->wherePass('IN', new \Collection($passes))
			->whereDate('IN', [self::DATE, self::NEXT])
			->update(['status' => Delivery::DONE, 'doneAt' => self::NEXT.' 10:00:00']);

		$read = function(array $dates): array {

			$states = DeliveryLib::getStates($this->eStructure, $dates, OfferLib::getByStructure($this->eStructure));
			$this->assertDecorPresent(array_all($states, fn(array $statuses) => ($statuses[\selling\Sale::DELIVERED]['count'] ?? 0) === PassSetting::UNDO_SAMPLE + 2), 'douze livrées par date');

			$queries = \Database::capture(function() use($states, &$found) {
				$found = DeliveryLib::getUndoableDates($this->eStructure, $states);
			});

			// Les livraisons lues par leur identifiant
			$mDelivery = Delivery::model();
			$read = 0;

			foreach($queries as $query) {
				if(
					str_contains($query, ' FROM `'.$mDelivery->getDatabase().'`.`'.$mDelivery->getTable().'`') and
					preg_match('/`id` IN \(([^)]+)\)/', $query, $ids) === 1
				) {
					$read += count(explode(',', $ids[1]));
				}
			}

			return [$found, count($queries), $read];

		};

		// Une première fois sans compter : les exercices de la structure restent en cache
		$read([self::DATE]);

		[$found, $queries, $delivered] = $read([self::DATE]);
		$this->assertEquals([[self::DATE], PassSetting::UNDO_SAMPLE], [$found, $delivered], 'dix livrées lues suffisent');

		[$found, $queriesTwo, $delivered] = $read([self::DATE, self::NEXT]);
		sort($found);
		$this->assertEquals([[self::DATE, self::NEXT], $queries, 2 * PassSetting::UNDO_SAMPLE], [$found, $queriesTwo, $delivered], 'deux dates en autant de requêtes, dix livrées chacune');

		$setPro = function(array $passes): void {
			// Sans CustomerLib::update() : le type d'un client abonné ne change plus dans le produit
			foreach($passes as $ePass) {
				\selling\Customer::model()->update($ePass['customer'], ['type' => \selling\Customer::PRO]);
			}
		};

		$setPro(array_slice($passes, 2));
		[$found, , $delivered] = $read([self::DATE]);
		$this->assertEquals([[self::DATE], PassSetting::UNDO_SAMPLE + 2], [$found, $delivered], 'aucune des dix ne repasse : les deux autres sont lues');

		$setPro(array_slice($passes, 0, 2));
		$this->assertEquals([], $read([self::DATE])[0], 'aucune de la date');

	}

	public function testQueries(): void {

		$deliveries = $this->subscribeFour();

		$this->assertTrue(DeliveryLib::updateSaleStatus($deliveries[1], \selling\Sale::PREPARED), 'décor : une préparée');

		$dates = $this->getDeliveries($deliveries[0]['pass'])->makeArray(fn(Delivery $e) => $e['date']);
		$cOffer = OfferLib::getByStructure($this->eStructure);

		$read = function(array $dates) use($cOffer): array {

			$queries = $this->countQueries(function() use($dates, $cOffer, &$states) {
				$states = DeliveryLib::getStates($this->eStructure, $dates, $cOffer);
			});

			return [array_sum(array_map(fn(array $statuses) => array_sum(array_column($statuses, 'count')), $states)), $queries];

		};

		$this->assertEquals([[4, 1], [16, 1], [0, 0]], [$read(array_slice($dates, 0, 1)), $read($dates), $read([])], 'une date, quatre dates, aucune');

	}

	/** @return list<Delivery> Les livraisons du 10 décembre, dans l'ordre des souscriptions */
	private function subscribeFour(): array {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4]);

		$deliveries = [];

		// Réglés : aucun acompte n'attend de facture finale, et leurs livraisons s'annulent (`Delivery::acceptCancel()`)
		foreach(['Rose', 'Luc', 'Ana', 'Zoé'] as $firstName) {
			$deliveries[] = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE] + $this->getPaid(self::SUBSCRIBED), $this->createCustomer($firstName, 'Des menus')), self::DATE);
		}

		$this->setClock(self::DATE);

		return $deliveries;

	}

	private function renderDates(): string {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'deliveries'])[1];
	}

	private function getEntry(string $html, string $route, string $date): \Dom\Element {
		return $this->findRendered($html, '.pass-dates > .util-table-row:has([name="batch[]"][value="'.$date.'"]) a[data-ajax="/pass/delivery:'.$route.'"]');
	}

	// Le panneau « Repasser à Confirmé » de la pastille « Livré » du 10, tel qu'il se lit
	private function openUndoPanel(): string {

		$action = $this->click($this->getEntry($this->renderDates(), 'undoCollection', self::DATE));

		return self::readRendered(array_first($this->renderAction($action, 'pass/delivery', 'undoCollection')[2]->getInstructions())->body);

	}

	// Un clic sur une entrée : ce que portent `data-ajax-body` et ses attributs `post-`, lu comme PHP le lit
	private function click(\Dom\Element $entry): \Action {

		$fields = json_decode($entry->getAttribute('data-ajax-body'), TRUE);

		foreach($entry->attributes as $attribute) {
			if(str_starts_with($attribute->name, 'post-')) {
				$fields[] = [substr($attribute->name, 5), $attribute->value];
			}
		}

		parse_str(implode('&', array_map(fn(array $field) => urlencode($field[0]).'='.urlencode($field[1]), $fields)), $input);

		return $this->runOpen(fn() => $this->runPage('pass/delivery', substr(strrchr($entry->getAttribute('data-ajax'), ':'), 1), 'POST', $input));

	}

}
?>
