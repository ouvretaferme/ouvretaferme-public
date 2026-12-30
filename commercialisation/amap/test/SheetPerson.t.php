<?php
namespace amap;

require_once __DIR__.'/SheetFixture.php';
require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La feuille de distribution rangée par personne, à l'écran.
 *
 * Ce qui s'y prouve :
 * 1. une personne compte une fois : son panier « l'un ou l'autre » a son rang sans faire une personne de plus,
 *    et elle n'est émargée que tous ses paniers émargés, celui-là compris ;
 * 2. « Tout émarger » émarge ce qui lui reste chez tous les producteurs de la feuille du bureau, et chez le seul
 *    producteur sur la sienne, sans buter sur un panier déjà émargé ;
 * 3. une vente qui réunit deux contrats, et le retard de la fiche, se lisent et s'encaissent sur un seul rang ;
 *    une livraison à venir n'y est pas en retard, et le papier garde la date de chacune, et compte une personne de deux
 *    contrats une fois ;
 * 4. « Encaisser » dit la personne, la somme et le moyen, et le rang encaissé porte de quoi annuler ce règlement ;
 * 5. l'annulation rend toutes les ventes à régler, ou aucune : le règlement noté ailleurs, corrigé ou déjà annulé, une
 *    vente close depuis, une autre personne, une autre fiche et un autre jour la refusent, sans rien supprimer ;
 * 6. avant le jour, la feuille n'a pas d'interrupteur ; les absents nomment leur contrat ;
 * 7. la recherche ignore les accents et la casse, trouve aussi le titulaire, et dit quand personne ne porte le nom.
 *
 * Lancement : dev/test package=amap file=SheetPerson
 */
class SheetPersonTest extends SubscriptionFixtureTest {

	use SheetFixture;
	use \util\ScreenNodeFixture;

	/** Sans le regroupement par titulaire, « Alice ou Zoé » compterait une troisième personne, et Alice serait émargée dès son premier panier. */
	public function testPersonCountedOnce() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eProducerSecond, $eDistribution, $eSubscriptionAlice, $eSubscriptionShared] = $this->peopleScene();

		$path = $this->sheetPath($eProducer, $eDistribution, 'amap');
		$document = $this->document($this->sheetHtml($path));

		$this->assertEquals(['Alice ou Zoé', 'Alice', 'Bruno'], $this->names($document), 'la feuille ne range pas un rang par personne qui retire');
		$this->assertEquals('Adhérents 2', $this->textAt($document, '.amap-sheet-search-title'), '« Alice ou Zoé » compte une personne de plus');
		$this->assertEquals('0 émargé sur 2', $this->textAt($document, '#'.$this->collectedId($eDistribution)), 'le compte de la feuille est faux avant l\'émargement');
		$this->assertEquals('0 émargé sur 2', $this->textAt($document, '#'.$this->collectedId($eDistribution, $eProducer)), 'le compte du premier producteur est faux');
		$this->assertEquals('0 émargé sur 1', $this->textAt($document, '#'.$this->collectedId($eDistribution, $eProducerSecond)), 'le compte du second producteur est faux');

		$cells = $this->renderedCells($this->render($this->executePageAction('amap/sheet:doCollect', $this->input($eProducer, $eDistribution, $eSubscriptionAlice, 'amap')), 'doCollect'));

		$this->assertEquals('0 émargé sur 2', strip_tags($cells['#'.$this->collectedId($eDistribution)]), 'Alice est émargée alors qu\'un panier « l\'un ou l\'autre » lui reste');
		$this->assertEquals('1 émargé sur 2', strip_tags($cells['#'.$this->collectedId($eDistribution, $eProducer)]), 'le producteur dont le panier est émargé ne le compte pas');
		$this->assertEquals($this->reloadCells($eProducer, $eDistribution, 'amap', array_keys($cells)), $cells, 'la réponse diffère de la feuille rechargée');

		$cells = $this->renderedCells($this->render($this->executePageAction('amap/sheet:doCollect', $this->input($eProducerSecond, $eDistribution, $eSubscriptionShared, 'amap')), 'doCollect'));

		$this->assertEquals('1 émargé sur 2', strip_tags($cells['#'.$this->collectedId($eDistribution)]), 'Alice n\'est pas émargée une fois ses deux paniers émargés');

	}

	/** « Tout émarger » du bureau couvre tous les producteurs, et un panier déjà émargé ne refuse pas les autres. */
	public function testCollectAll() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eProducer, $eProducerSecond, $eDistribution, $subscriptions] = $this->allScene();
		[$eSubscription, $eSubscriptionOther, $eSubscriptionSecond] = $subscriptions;

		$input = $this->input($eProducer, $eDistribution, $eSubscription, 'amap');

		$this->assertTrue($this->hasCollectAll($eProducer, $eDistribution, $eSubscription, 'amap'), 'trois paniers à émarger ne proposent pas « Tout émarger »');

		$this->executePageAction('amap/sheet:doCollect', $input);

		$this->assertTrue($this->hasCollectAll($eProducer, $eDistribution, $eSubscription, 'amap'), 'deux paniers restants ne proposent pas « Tout émarger »');

		$action = $this->executePageAction('amap/sheet:doCollect', $input + ['all' => '1']);

		$this->assertTrue($action instanceof \ViewAction, 'un panier déjà émargé refuse « Tout émarger »');
		$this->assertEquals([TRUE, TRUE, TRUE], $this->collected($eDistribution, $subscriptions), '« Tout émarger » laisse un panier de la personne');

		$cells = $this->renderedCells($this->render($action, 'doCollect'));

		$this->assertEquals([''], array_values(array_filter($cells, fn(string $selector) => str_starts_with($selector, '#amap-sheet-all-'), ARRAY_FILTER_USE_KEY)), '« Tout émarger » reste proposé quand tout est émargé');
		$this->assertEquals($this->reloadCells($eProducer, $eDistribution, 'amap', array_keys($cells)), $cells, 'la réponse diffère de la feuille rechargée');
		$this->assertEquals('1 émargé sur 1', strip_tags($cells['#'.$this->collectedId($eDistribution)]), 'la réponse ne compte pas la personne émargée');
		$this->assertTrue(isset($cells['#amap-sheet-collect-'.$eSubscriptionOther['id']], $cells['#amap-sheet-collect-'.$eSubscriptionSecond['id']]), 'la réponse laisse un interrupteur à « Émarger »');

	}

	/** Chez le producteur, « Tout émarger » s'arrête à ses paniers : ceux de l'autre producteur ne sont pas sur sa feuille. */
	public function testCollectAllStaysWithTheProducer() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eProducer, $eProducerSecond, $eDistribution, $subscriptions] = $this->allScene();

		$this->connect($this->userProducer);

		$this->executePageAction('amap/sheet:doCollect', $this->input($eProducer, $eDistribution, $subscriptions[0], 'producer') + ['all' => '1']);

		$this->assertEquals([TRUE, TRUE, FALSE], $this->collected($eDistribution, $subscriptions), 'le producteur émarge un panier d\'un autre producteur, ou laisse un des siens');

	}

	/** Une vente porte les deux contrats d'une fiche : sans le partage des rangs, elle s'afficherait et s'encaisserait deux fois. */
	public function testSaleOnOneRow() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, $eSubscription, $eSubscriptionOther, $eSalePast, $eSale] = $this->saleScene();

		$rows = $this->viewData($this->sheetPath($eProducer, $eDistribution, 'producer'))->cProducer[$eProducer['id']]['cSubscription']
			->find(fn(Subscription $eSubscriptionRow) => $eSubscriptionRow->is($eSubscription) or $eSubscriptionRow->is($eSubscriptionOther));

		$this->assertEquals([$eSale['id'], $eSale['id']], array_values($rows->makeArray(fn(Subscription $eSubscriptionRow) => $eSubscriptionRow['eSale']['id'])), 'témoin : les deux contrats ne partagent pas la vente du jour');

		$carrying = $rows->find(fn(Subscription $eSubscriptionRow) => $eSubscriptionRow['cSalePayable']->notEmpty());

		$this->assertEquals(1, $carrying->count(), 'la vente des deux contrats s\'encaisse sur les deux rangs');

		$eSubscriptionCarrying = $carrying->first();
		$eSubscriptionBare = $rows->find(fn(Subscription $eSubscriptionRow) => $eSubscriptionRow->is($eSubscriptionCarrying) === FALSE)->first();

		$this->assertEquals([$eSalePast['id']], array_values($eSubscriptionCarrying['cSaleForgotten']->getIds()), 'le rang de la vente ne porte pas le retard de la fiche');
		$this->assertEquals([], $eSubscriptionBare['cSaleForgotten']->getIds(), 'le retard de la fiche se lit sur les deux rangs');

		$total = round($eSalePast['priceIncludingVat'] + $eSale['priceIncludingVat'], 2);

		$this->assertEquals([$total, 0.0], [$eSubscriptionCarrying['amountPayable'], $eSubscriptionBare['amountPayable']], 'les deux rangs demandent la même somme');

		$document = $this->document($this->sheetHtml($this->sheetPath($eProducer, $eDistribution, 'producer')));

		$this->assertTrue(str_contains($this->textAt($document, '#amap-sheet-payment-'.$eSubscriptionCarrying['id']), 'Encaisser '.$this->money($total)), '« Encaisser » ne dit pas sa somme');
		$this->assertEquals('Compté dans les '.$this->money($eSale['priceIncludingVat']), $this->textAt($document, '#amap-sheet-payment-'.$eSubscriptionBare['id']), 'le second rang ne dit pas où sa vente est comptée');

		$method = ['method' => $this->methodCash()];

		$this->assertEquals([\FailAction::class, 'SubscriptionDistribution::pay.empty'], $this->executePage('amap/sheet:doPay', $this->input($eProducer, $eDistribution, $eSubscriptionBare, 'producer') + $method), 'le rang sans vente à lui encaisse celle de l\'autre');

	}

	/** La feuille d'une date à venir porte la vente d'avant elle, qui n'est en retard qu'une fois son jour passé. */
	public function testLateOnlyOncePassed() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, , , $eSalePast] = $this->saleScene();

		$path = $this->sheetPath($eProducer, $eDistribution, 'producer');
		$amount = $this->money($eSalePast['priceIncludingVat']);
		$read = fn(): string => $this->flatten($this->sheetHtml($path));

		$this->assertTrue(str_contains($read(), $amount.' en retard 1 livraison'), 'une livraison passée et non réglée ne se dit pas en retard');

		$datePast = \selling\Sale::model()->select(['shopDate' => ['deliveryDate']])->whereId($eSalePast['id'])->get()['shopDate']['deliveryDate'];
		$this->setClock($datePast.' 08:00:00');

		$html = $read();

		$this->assertFalse(str_contains($html, 'en retard'), 'une livraison du jour se dit en retard sur la feuille de la date suivante');
		$this->assertTrue(str_contains($html, $amount.' non réglé 1 livraison'), 'la vente d\'avant n\'est plus sur la feuille de la date suivante');

	}

	/** Le papier ne se déplie pas : la feuille imprimée garde la date de chaque livraison passée, et ne dit la vente des deux contrats qu'une fois. */
	public function testPrintKeepsTheDates() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDistribution, , , $eSalePast, $eSale] = $this->saleScene();

		$this->connect(self::USER);

		$data = $this->pdfData($this->getStructure($this->amap), $eDistribution);
		$html = $this->flatten(new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected));

		$datePast = \selling\Sale::model()->select(['shopDate' => ['deliveryDate']])->whereId($eSalePast['id'])->get()['shopDate']['deliveryDate'];

		$this->assertEquals(1, substr_count($html, '+ '.$this->money($eSalePast['priceIncludingVat']).' non réglé du '.\util\DateUi::numeric($datePast, str_starts_with($datePast, (string)\Clock::year()) ? \util\DateUi::DAY_MONTH : \util\DateUi::DATE)), 'la feuille imprimée perd la date d\'une livraison à régler, ou la dit deux fois');
		$this->assertEquals(1, substr_count($html, $this->money($eSale['priceIncludingVat']).' À régler'), 'la feuille imprimée ne dit pas une seule fois la vente du jour');
		$this->assertEquals(1, substr_count($html, ' 2 adhérents à servir'), 'le récapitulatif imprimé compte les trois paniers de Noé et de Bruno, et non les deux personnes');

		$this->setClock(((int)substr($datePast, 0, 4) + 1).'-12-31 08:00:00');

		$data = $this->pdfData($this->getStructure($this->amap), $eDistribution);
		$html = $this->flatten(new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected));

		$this->assertEquals(1, substr_count($html, ' non réglé du '.\util\DateUi::numeric($datePast, \util\DateUi::DATE)), 'une livraison à régler d\'une autre année ne dit pas son année');

	}

	/** Ce qu'un geste vient d'encaisser se lit et s'annule : les deux ventes redeviennent à régler, au centime. */
	public function testPayThenCancel() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, $eSubscription, , $eSalePast, $eSale] = $this->saleScene();

		$eSubscriptionCarrying = $this->carrying($eProducer, $eDistribution);
		$input = $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'producer');
		$before = $this->reloadCells($eProducer, $eDistribution, 'producer', ['#amap-sheet-payment-'.$eSubscriptionCarrying['id']]);
		$total = $this->money(round($eSalePast['priceIncludingVat'] + $eSale['priceIncludingVat'], 2));

		$action = $this->executePageAction('amap/sheet:doPay', $input + ['method' => $this->methodCash()]);
		$data = $this->dataOf($action);

		$this->assertEquals('Noé ZZTEST G2 a réglé '.$total.' (espèces).', $this->flatten(AlertUi::getSuccess(...$data->success)), 'le message ne dit pas qui a réglé, combien et par quel moyen');

		$document = $this->document($this->renderedCells($this->withoutJs($this->render($action)))['#amap-sheet-payment-'.$eSubscriptionCarrying['id']]);
		$button = $document->querySelector('[data-ajax="/amap/sheet:doPayCancel"]');

		$this->assertTrue(str_starts_with($this->flatten($document->body->innerHTML), $total.' reçus, espèces Ce jour et 1 autre livraison'), 'le rang ne dit pas ce qu\'il vient de recevoir');
		$this->assertEquals('Annuler le règlement de '.$total.' ? Les 2 livraisons seront de nouveau à régler.', $this->flatten($button->getAttribute('data-confirm')), 'la confirmation ne dit ni la somme ni ce qui suit');
		$this->assertEquals([\selling\Sale::PAID, \selling\Sale::PAID], $this->statuses($eSalePast, $eSale), 'témoin : les ventes ne sont pas réglées');

		$action = $this->executePageAction('amap/sheet:doPayCancel', $input + ['key' => $button->getAttribute('post-key')]);

		$this->assertTrue($action instanceof \ViewAction, 'le règlement ne s\'annule pas');
		$this->assertEquals('Vous avez annulé le règlement de '.$total.'.', $this->flatten(AlertUi::getSuccess(...$this->dataOf($action)->success)), 'le message ne dit pas la somme annulée');
		$this->assertEquals(0, $this->countPaid($eSalePast, $eSale), 'un règlement annulé reste écrit');
		$this->assertEquals($before, array_intersect_key($this->renderedCells($this->withoutJs($this->render($action))), $before), 'le rang ne redevient pas ce qu\'il était avant l\'encaissement');

		$this->assertEquals([\FailAction::class, 'SubscriptionDistribution::payCancel.changed'], $this->executePage('amap/sheet:doPayCancel', $input + ['key' => $data->paid['key']]), 'un règlement déjà annulé s\'annule encore');

	}

	/** La clé seule ouvre l'annulation : ni une autre personne, ni un autre rang, ni un autre jour, ni une clé fabriquée. */
	public function testCancelNeedsItsKey() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, , , $eSalePast, $eSale, $eSubscriptionBruno] = $this->saleScene();

		$eSubscriptionCarrying = $this->carrying($eProducer, $eDistribution);

		$this->connect(self::USER);

		$key = $this->dataOf($this->executePageAction('amap/sheet:doPay', $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'amap') + ['method' => $this->methodCash()]))->paid['key'];
		$outdated = [\FailAction::class, 'SubscriptionDistribution::payCancel.outdated'];

		$ids = \payment\Payment::model()->select('id')->whereSale('IN', [$eSalePast['id'], $eSale['id']])->getColumn('id');

		$this->assertEquals($outdated, $this->executePage('amap/sheet:doPayCancel', $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'amap') + ['key' => implode('-', $ids)]), 'des identifiants postés suffisent à supprimer des règlements');
		$this->assertEquals($outdated, $this->executePage('amap/sheet:doPayCancel', $this->input($eProducer, $eDistribution, $eSubscriptionBruno, 'amap') + ['key' => $key]), 'la clé d\'une fiche vaut pour une autre');

		$this->connect($this->userProducer);

		$this->assertEquals($outdated, $this->executePage('amap/sheet:doPayCancel', $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'producer') + ['key' => $key]), 'une autre personne annule un règlement qu\'elle n\'a pas noté');

		$this->connect(self::USER);
		$this->setClock(date('Y-m-d', strtotime($this->getDeliveryDate($eDistribution).' + 1 day')).' 09:00:00');

		$this->assertEquals($outdated, $this->executePage('amap/sheet:doPayCancel', $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'amap') + ['key' => $key]), 'le règlement s\'annule encore le lendemain');
		$this->assertEquals(2, $this->countPaid($eSalePast, $eSale), 'un refus a supprimé un règlement');

		$this->setClock($this->getDeliveryDate($eDistribution).' 19:00:00');

		$this->assertTrue($this->executePageAction('amap/sheet:doPayCancel', $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'amap') + ['key' => $key]) instanceof \ViewAction, 'témoin : le bureau n\'annule pas le règlement qu\'il vient de noter');
		$this->assertEquals(0, $this->countPaid($eSalePast, $eSale), 'l\'annulation du bureau laisse un règlement');

	}

	/** Une vente ou un règlement qui a changé depuis refuse tout le geste : l'autre vente garde le sien. */
	public function testCancelAllOrNothing() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, , , $eSalePast, $eSale] = $this->saleScene();

		$eSubscriptionCarrying = $this->carrying($eProducer, $eDistribution);
		$input = $this->input($eProducer, $eDistribution, $eSubscriptionCarrying, 'producer');
		$input['key'] = $this->dataOf($this->executePageAction('amap/sheet:doPay', $input + ['method' => $this->methodCash()]))->paid['key'];

		$refused = [\FailAction::class, 'SubscriptionDistribution::payCancel.refused'];

		// La dernière des deux ventes est touchée : jugée après la suppression de la première, elle la laisserait partir.
		$eSaleLast = \selling\Sale::model()->select(['id', 'closed'])->whereId('IN', [$eSalePast['id'], $eSale['id']])->sort(['id' => SORT_DESC])->limit(1)->get();
		$ePaymentLast = \payment\Payment::model()->select(['id', 'locked', 'updatable', 'onlineRefunded', 'amountIncludingVat'])->whereSale($eSaleLast)->whereStatus(\payment\Payment::PAID)->get();

		// Écritures directes : la clôture, l'import au cahier et le rapprochement s'éprouvent chez eux, seul compte ici l'état qu'ils laissent.
		\selling\Sale::model()->update($eSaleLast, ['closed' => TRUE]);
		$this->assertEquals($refused, $this->executePage('amap/sheet:doPayCancel', $input), 'le règlement d\'une vente close s\'annule');
		\selling\Sale::model()->update($eSaleLast, ['closed' => FALSE]);

		\payment\Payment::model()->update($ePaymentLast, ['locked' => TRUE]);
		$this->assertEquals($refused, $this->executePage('amap/sheet:doPayCancel', $input), 'un règlement passé au cahier de caisse s\'annule');
		\payment\Payment::model()->update($ePaymentLast, ['locked' => FALSE]);

		\payment\Payment::model()->update($ePaymentLast, ['updatable' => FALSE]);
		$this->assertEquals($refused, $this->executePage('amap/sheet:doPayCancel', $input), 'un règlement rapproché de la banque s\'annule');
		\payment\Payment::model()->update($ePaymentLast, ['updatable' => TRUE]);

		\payment\Payment::model()->update($ePaymentLast, ['onlineRefunded' => TRUE]);
		$this->assertEquals($refused, $this->executePage('amap/sheet:doPayCancel', $input), 'un règlement remboursé en ligne s\'annule');
		\payment\Payment::model()->update($ePaymentLast, ['onlineRefunded' => FALSE]);

		$amount = $ePaymentLast['amountIncludingVat'];

		\payment\Payment::model()->update($ePaymentLast, ['amountIncludingVat' => $amount + 1.0]);
		$this->assertEquals([\FailAction::class, 'SubscriptionDistribution::payCancel.changed'], $this->executePage('amap/sheet:doPayCancel', $input), 'un règlement corrigé depuis s\'annule sous sa nouvelle somme');
		\payment\Payment::model()->update($ePaymentLast, ['amountIncludingVat' => $amount]);

		$this->assertEquals(2, $this->countPaid($eSalePast, $eSale), 'un refus a supprimé le règlement de l\'autre vente');
		$this->assertTrue($this->executePageAction('amap/sheet:doPayCancel', $input) instanceof \ViewAction, 'témoin : le règlement remis en état ne s\'annule pas');

	}

	/** Les paniers ne s'émargent qu'une fois servis : la veille, la feuille dit à partir de quand, sans interrupteur éteint. */
	public function testBeforeTheDay() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $eDistribution] = $this->peopleScene();

		$this->setClock(date('Y-m-d', strtotime($this->getDeliveryDate($eDistribution).' - 1 day')).' 18:00:00');

		$html = $this->sheetHtml($this->sheetPath($eProducer, $eDistribution, 'amap'));
		$document = $this->document($html);

		$this->assertEquals(NULL, $document->querySelector('.field-switch'), 'un interrupteur éteint se montre avant le jour');
		$this->assertTrue(str_contains($this->flatten($html), 'Vous pourrez émarger à partir du '.lcfirst(DistributionUi::getDistributionTitle($this->viewData($this->sheetPath($eProducer, $eDistribution, 'amap'))->eDistribution)).'.'), 'la feuille ne dit pas à partir de quand on émarge');
		$this->assertEquals(3, $document->querySelectorAll('.amap-sheet-member')->length, 'témoin : la feuille de la veille ne montre pas ses adhérents');

	}

	/** Une adhérente de deux contrats n'est absente que d'un : la liste nomme lequel. */
	public function testAbsentNamesItsContract() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $eDistribution, $eSubscriptionAlice] = $this->peopleScene();

		$eContract = Contract::model()->select('name')->whereId($eSubscriptionAlice['contract'])->get();

		SubscriptionDistribution::model()
			->whereSubscription($eSubscriptionAlice)
			->whereDistribution($eDistribution)
			->update(['status' => SubscriptionDistribution::ABSENT]);

		foreach(['amap', 'producer'] as $origin) {

			$this->connect($origin === 'amap' ? self::USER : $this->userProducer);

			$absent = $this->textAt($this->document($this->sheetHtml($this->sheetPath($eProducer, $eDistribution, $origin))), '.amap-sheet-absents li');

			$this->assertTrue(str_starts_with($absent, 'Alice ') and str_contains($absent, $eContract['name']), 'l\'absente ne dit pas son contrat ('.$origin.') : '.$absent);

		}

	}

	/** Une file se cherche au téléphone, sans accent ni majuscule, par le nom de qui retire comme par celui du titulaire. */
	public function testSearch() {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $eDistribution] = $this->peopleScene();

		$result = $this->playScreen(
			['commercialisation/amap/static/js/sheet.js'],
			['sheet' => $this->sheetHtml($this->sheetPath($eProducer, $eDistribution, 'amap'))],
			[],
			'
				open(screens.sheet);

				const read = value => {
					type(get(`[name="search"]`), value);
					return [
						[...document.querySelectorAll(".amap-sheet-member")].filter(member => member.classList.contains("hide") === false).map(member => member.querySelector(".amap-sheet-person").textContent.trim().replaceAll(" ZZTEST G2", "")),
						get(".amap-sheet-none").classList.contains("hide")
					];
				};

				return {
					accent: read("ZOE"),
					several: read("ALICE"),
					order: read("zoé alice"),
					button: read("émarger"),
					none: read("Personne"),
					empty: read("")
				};
			'
		);

		$this->assertEquals([['Alice ou Zoé'], TRUE], $result['accent'], '« ZOE » ne trouve pas Zoé');
		$this->assertEquals([['Alice ou Zoé', 'Alice'], TRUE], $result['several'], 'une personne garde un seul de ses rangs');
		$this->assertEquals([['Alice ou Zoé'], TRUE], $result['order'], 'deux mots dans un autre ordre que le nom ne trouvent personne');
		$this->assertEquals([[], FALSE], $result['button'], 'la recherche lit autre chose que les noms');
		$this->assertEquals([[], FALSE], $result['none'], 'un nom absent laisse la feuille vide sans rien dire');
		$this->assertEquals([['Alice ou Zoé', 'Alice', 'Bruno'], TRUE], $result['empty'], 'la recherche vidée ne rend pas la feuille entière');

	}

	/**
	 * Le jour d'une distribution, deux producteurs. Alice a un panier chez chacun, le second à retirer par elle ou par
	 * Zoé ; Bruno en a un chez le premier. `[producteur, second producteur, date, souscription d'Alice, sa souscription partagée]`,
	 * sous le compte du bureau.
	 */
	private function peopleScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();
		[$eProducerSecond, $eContractSecond, $eProductSecond] = $this->producerSecond($eStructureAmap, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 1);
		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice');

		$eSubscriptionAlice = $this->engage($eStructureAmap, $eContract, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);
		$eSubscriptionShared = $this->engage($eStructureAmap, $eContractSecond, $eCustomerAlice, $eProductSecond, $ePoint, $cDistribution);
		$this->share($eSubscriptionShared, $this->customer($eStructureAmap, 'Zoé'), Subscription::EITHER, $this->nth($cDistribution, 0));

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Bruno'), $eProduct, $ePoint, $cDistribution);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:30:00');
		$this->connect(self::USER);

		return [$this->producer($eContract), $eProducerSecond, $eDistribution, $eSubscriptionAlice, $eSubscriptionShared];

	}

	/** Le jour d'une distribution, une personne et trois paniers : deux contrats chez le premier producteur, un chez le second. */
	private function allScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);

		[$eProducerSecond, $eContractSecond, $eProductSecond] = $this->producerSecond($eStructureAmap, $cDistribution);

		$eCustomer = $this->customer($eStructureAmap, 'Noé');

		$subscriptions = [
			$this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution),
			$this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution),
			$this->engage($eStructureAmap, $eContractSecond, $eCustomer, $eProductSecond, $ePoint, $cDistribution)
		];

		$eDistribution = $this->nth($cDistribution, 1);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:30:00');
		$this->connect(self::USER);

		return [$eStructureAmap, $this->producer($eContract), $eProducerSecond, $eDistribution, $subscriptions];

	}

	/**
	 * Le jour de la deuxième distribution, Noé a deux contrats réglés à chaque distribution chez le même producteur : une
	 * vente passée et une du jour, livrées et à régler, chacune des deux contrats. Bruno a la sienne.
	 * `[producteur, date, souscription, autre souscription, vente passée, vente du jour, souscription de Bruno]`, sous le compte du producteur.
	 */
	private function saleScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$eCustomer = $this->customer($eStructureAmap, 'Noé');
		$eProducer = $this->producer($eContract);

		$eDistributionPast = $this->nth($cDistribution, 0);
		$eDistribution = $this->nth($cDistribution, 1);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$eSubscriptionOther = $this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

		[$eSalePast, $eSale] = $this->deliveredSales($eProducer, $eDistributionPast, $eDistribution);

		$eSubscriptionBruno = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Bruno'), $eProduct, $ePoint, $cDistribution);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:30:00');
		$this->connect($this->userProducer);

		return [$eProducer, $eDistribution, $eSubscription, $eSubscriptionOther, $eSalePast, $eSale, $eSubscriptionBruno];

	}

	/** Le rang qui porte la vente du jour et le retard de la fiche. */
	private function carrying(Producer $eProducer, Distribution $eDistribution): Subscription {

		return $this->viewData($this->sheetPath($eProducer, $eDistribution, 'producer'))->cProducer[$eProducer['id']]['cSubscription']
			->find(fn(Subscription $eSubscription) => $eSubscription['cSalePayable']->notEmpty())
			->first();

	}

	private function hasCollectAll(Producer $eProducer, Distribution $eDistribution, Subscription $eSubscription, string $origin): bool {

		return ($this->document($this->sheetHtml($this->sheetPath($eProducer, $eDistribution, $origin)))->querySelector('.amap-sheet-member:has(#amap-sheet-collect-'.$eSubscription['id'].') .amap-sheet-name [data-ajax="/amap/sheet:doCollect"][post-all="1"]') !== NULL);

	}

	/** @param Subscription[] $subscriptions @return bool[] */
	private function collected(Distribution $eDistribution, array $subscriptions): array {

		return array_map(fn(Subscription $eSubscription) => SubscriptionDistribution::model()
			->select('collectedAt')
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get()['collectedAt'] !== NULL, $subscriptions);

	}

	private function countPaid(\selling\Sale ...$sales): int {

		return \payment\Payment::model()
			->whereSale('IN', array_column(array_map(fn(\selling\Sale $eSale) => ['id' => $eSale['id']], $sales), 'id'))
			->whereStatus(\payment\Payment::PAID)
			->count();

	}

	private function statuses(\selling\Sale ...$sales): array {
		return array_map(fn(\selling\Sale $eSale) => \selling\SaleLib::getById($eSale['id'])['paymentStatus'], $sales);
	}

	private function names(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $element) => str_replace(' ZZTEST G2', '', trim($element->textContent)), iterator_to_array($document->querySelectorAll('.amap-sheet-person'), FALSE));
	}

	private function textAt(\Dom\HTMLDocument $document, string $selector): string {
		return $this->flatten($document->querySelector($selector)->innerHTML);
	}

	private function document(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$html, LIBXML_NOERROR);
	}

	private function dataOf(\ViewAction $action): \stdClass {
		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
	}

	private function withoutJs(array $instructions): array {
		return array_filter($instructions, fn(array $instruction) => $instruction[0] !== 'js');
	}

	private function money(float $value): string {
		return $this->flatten(\util\TextUi::money($value));
	}

}
?>
