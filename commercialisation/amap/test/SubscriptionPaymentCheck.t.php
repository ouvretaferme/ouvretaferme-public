<?php
namespace amap;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * Le chèque d'une échéance et son report, depuis l'onglet Règlements du producteur et la page d'une
 * échéance (`SubscriptionPaymentLib::receiveChecks()`, `postpone()`).
 *
 * Ce qui s'y prouve, sur 600 € en 12 échéances de 50 €, au chèque par défaut :
 * 1. « Chèque reçu » note le jour et le compte, une fois, jamais sur une échéance réglée, et
 *    « Chèque non reçu » l'efface ;
 * 2. « Noter les chèques reçus », au singulier pour le dernier, note d'un geste toutes les échéances à remettre
 *    de la souscription, et le groupe « Chèques à remettre » compte ce qui reste ;
 * 3. « Reporter » pose la date de l'échéance suivante à régler et garde la sienne, refuse la dernière,
 *    une réglée et une dont le chèque est reçu, et « Annuler le report » la rend à sa date ;
 * 4. le montant d'une échéance dont le chèque est reçu, ou reportée depuis une date passée, ne bouge
 *    plus quand le producteur change le nombre d'échéances ;
 * 5. la page d'une date garde l'échéance reportée depuis elle à part, et son filtre compte par moyen ;
 * 6. « Relancer » écrit à chaque adhérent du groupe qui a une adresse, et à lui seul ;
 * 7. un contrat à plusieurs moyens n'attend aucun chèque tant que le producteur n'en a pas noté un reçu pour la
 *    souscription, même quand le chèque est son moyen par défaut ou qu'une échéance s'est réglée par chèque. Ce
 *    premier chèque annulé, il n'en attend plus. Un contrat au chèque seul en attend dès la signature ;
 * 8. la roue d'une échéance note dès la signature tous les chèques de la souscription, et la fiche dit de chaque
 *    échéance ce qu'en dit l'onglet Règlements de l'adhérent.
 *
 * Décor : `SubscriptionFixtureTest`, douze distributions à 50 €, une échéance le jour de chacune, aux
 * espèces et au chèque, le chèque par défaut, la date du jour posée à la première.
 *
 * Lancement : dev/test package=amap file=SubscriptionPaymentCheck
 */
class SubscriptionPaymentCheckTest extends SubscriptionFixtureTest {

	use \mail\RefusedMailFixture;

	/** Même raison que `SheetTest::tearDown()` : les moyens se mémoïsent par processus. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache(new \structure\Structure(['id' => $this->structureFirst]));

	}

	public function testACheckIsReceivedOnceAndUnreceived(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Aurore');

		if($eSubscription === NULL) {
			return;
		}

		$id = $this->payment($eSubscription, $dueDates[2])['id'];

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $id]), 'le chèque n\'est pas noté reçu');

		$eSubscriptionPayment = $this->payment($eSubscription, $dueDates[2]);
		$this->assertEquals([$dueDates[0], $this->getUser($this->userProducer)['id']], [$eSubscriptionPayment['checkReceivedAt'], $eSubscriptionPayment['checkReceivedBy']['id']], 'le chèque n\'est pas reçu aujourd\'hui par le producteur');

		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::receiveCheck'], $this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $id]), 'un chèque reçu se note reçu une seconde fois');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]), 'le chèque ne revient pas à remettre');
		$this->assertEquals(NULL, $this->payment($eSubscription, $dueDates[2])['checkReceivedAt'], 'le chèque reste reçu');
		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::unreceiveCheck'], $this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]), 'un chèque à remettre s\'annule');

		// Une échéance réglée ne dit plus que son règlement.
		$idPaid = $this->payment($eSubscription, $dueDates[0])['id'];
		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[0]), $this->methodCheck());

		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::receiveCheck'], $this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $idPaid]), 'le chèque d\'une échéance réglée se note reçu');

	}

	public function testChecksReceivedTogetherLeaveTheGroup(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Bertille');

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[0]), $this->methodCheck());
		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[1])]));

		$this->assertEquals([10, 1, 500.0], $this->checksRow($eProducer, $eSubscription), 'le groupe ne compte pas dix chèques à remettre pour 500 € et un reçu');
		$this->assertEquals(['Noter les chèques reçus'], $this->receiveButtons($eSubscription), 'le bouton de dix chèques ne dit pas son geste');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doReceiveChecks', ['subscription' => $eSubscription['id']]), '« Noter les chèques reçus » ne note rien');

		$received = SubscriptionPayment::model()
			->whereSubscription($eSubscription)
			->whereCheckReceivedAt('!=', NULL)
			->count();

		$this->assertEquals(11, $received, '« Noter les chèques reçus » ne note pas les dix chèques à remettre');
		$this->assertEquals(NULL, $this->checksRow($eProducer, $eSubscription), 'la souscription reste au groupe');
		$this->assertEquals([], $this->receiveButtons($eSubscription), 'le bouton reste sans chèque à remettre');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $this->payment($eSubscription, $dueDates[11])['id']]), 'témoin : le dernier chèque ne se note plus non reçu');
		$this->assertEquals(['Noter le chèque reçu'], $this->receiveButtons($eSubscription), 'le bouton d\'un seul chèque ne dit pas son geste');

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[11])]));

		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::receiveCheck'], $this->executePage('amap/subscriptionPayment:doReceiveChecks', ['subscription' => $eSubscription['id']]), '« Noter les chèques reçus » sans chèque à remettre ne refuse pas');

	}

	public function testAPaymentIsPostponedToTheNextAndBack(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Clément');

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[1]), $this->methodCheck());

		$id = $this->payment($eSubscription, $dueDates[0])['id'];

		// La deuxième est réglée : le report va à la troisième.
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $id]), 'l\'échéance ne se reporte pas');

		$eSubscriptionPayment = SubscriptionPaymentLib::getById($id, ['dueAt', 'postponedFrom', 'amount']);
		$this->assertEquals([$dueDates[2], $dueDates[0], 50.0], [$eSubscriptionPayment['dueAt'], $eSubscriptionPayment['postponedFrom'], $eSubscriptionPayment['amount']], 'l\'échéance ne passe pas à la date suivante à régler, à son montant');

		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::postpone'], $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $id]), 'une échéance reportée se reporte de nouveau');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doUnpostpone', ['id' => $id]), 'le report ne s\'annule pas');

		$eSubscriptionPayment = SubscriptionPaymentLib::getById($id, ['dueAt', 'postponedFrom']);
		$this->assertEquals([$dueDates[0], NULL], [$eSubscriptionPayment['dueAt'], $eSubscriptionPayment['postponedFrom']], 'l\'échéance ne revient pas à sa date');

		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::unpostpone'], $this->executePage('amap/subscriptionPayment:doUnpostpone', ['id' => $id]), 'une échéance à sa date annule un report');

		// La dernière, une réglée, une dont le chèque est reçu.
		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::postpone'], $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $this->payment($eSubscription, $dueDates[11])['id']]), 'la dernière échéance se reporte');
		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::postpone'], $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $this->payment($eSubscription, $dueDates[1])['id']]), 'une échéance réglée se reporte');

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[3])]));
		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::postpone'], $this->executePage('amap/subscriptionPayment:doPostpone', ['id' => $this->payment($eSubscription, $dueDates[3])['id']]), 'une échéance dont le chèque est reçu se reporte');

	}

	/** La demande du lot nombre-echeances : un chèque reçu d'avance garde son échéance et son montant. */
	public function testAReceivedCheckKeepsItsPaymentWhenTheCountChanges(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Delphine');

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[0]), $this->methodCheck());
		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[5])]));

		$this->changeCount($eSubscription, 6);

		$eSubscriptionPayment = $this->payment($eSubscription, $dueDates[5]);

		$this->assertTrue($eSubscriptionPayment->notEmpty(), 'l\'échéance dont le chèque est reçu sort au changement de nombre');
		$this->assertEquals([50.0, $dueDates[0]], [$eSubscriptionPayment['amount'], $eSubscriptionPayment['checkReceivedAt']], 'l\'échéance dont le chèque est reçu change de montant ou perd son chèque');
		$this->assertEquals(600.0, round(array_sum($this->amounts($eSubscription)), 2), 'l\'échéancier ne fait plus 600 €');

	}

	public function testAPaymentPostponedFromAPastDateKeepsItsAmount(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Étienne');

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::postpone($this->payment($eSubscription, $dueDates[0]));

		$this->setClock(new \DateTimeImmutable($dueDates[0])->modify('+1 day')->format('Y-m-d').' 12:00:00');

		$this->changeCount($eSubscription, 6);

		$amounts = SubscriptionPayment::model()
			->select(['amount'])
			->whereSubscription($eSubscription)
			->wherePostponedFrom($dueDates[0])
			->getColumn('amount');

		$this->assertEquals([50.0], $amounts, 'l\'échéance reportée depuis une date passée sort ou change de montant au changement de nombre');

	}

	public function testTheDatePageKeepsThePostponedApartAndFiltersByMethod(): void {

		[$eSubscription, $dueDates, $eProducer, $eSubscriptionOther] = $this->checkScene('Fanny', others: ['Gilles' => '']);

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::pay($this->payment($eSubscriptionOther, $dueDates[0]), $this->methodCash());
		SubscriptionPaymentLib::postpone($this->payment($eSubscription, $dueDates[0]));

		// Un chèque reçu pour une autre date : celles de cette souscription se lisent au chèque.
		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[3])]));

		$path = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements/echeances/'.$dueDates[0];

		$data = $this->viewData($path, ['id' => $this->structureFirst, 'amap' => $eProducer['id'], 'date' => $dueDates[0]]);

		$this->assertEquals(2, $data->count, 'la page ne compte pas l\'échéance réglée et la reportée');
		$this->assertEquals([1, 50.0, $dueDates[1], 1, 0], [$data->figures['postponedCount'], $data->figures['postponed'], $data->figures['postponedAt'], $data->figures['paidCount'], $data->figures['dueCount']], 'la reportée compte à régler, ou sans sa date de report');
		$counts = [];

		foreach($data->cMethod as $eMethod) {
			$counts[$eMethod['id']] = $eMethod['count'];
		}

		ksort($counts);

		$this->assertEquals([min($this->methodCash(), $this->methodCheck()) => 1, max($this->methodCash(), $this->methodCheck()) => 1], $counts, 'le filtre ne compte pas une échéance par moyen');

		$data = $this->viewData($path, ['id' => $this->structureFirst, 'amap' => $eProducer['id'], 'date' => $dueDates[0], 'method' => $this->methodCheck()]);

		$this->assertEquals([$eSubscription['id']], array_values(array_unique($data->cSubscriptionPayment->getColumnCollection('subscription')->getIds())), 'le filtre du chèque garde l\'échéance aux espèces');

		// La page de la date d'arrivée porte l'échéance reportée parmi celles à régler.
		$data = $this->viewData('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements/echeances/'.$dueDates[1], ['id' => $this->structureFirst, 'amap' => $eProducer['id'], 'date' => $dueDates[1]]);
		$this->assertEquals([3, 0], [$data->figures['dueCount'], $data->figures['postponedCount']], 'la date du report ne porte pas l\'échéance reportée à régler');

	}

	public function testTheReminderWritesToEachCustomerWithAnAddress(): void {

		[$eSubscription, $dueDates, $eProducer, , $eSubscriptionReceived] = $this->checkScene('Hector', 'hector@example.org', ['Inès' => '', 'Jules' => 'jules@example.org'], only: TRUE);

		if($eSubscription === NULL) {
			return;
		}

		$this->expectRefusedMail();

		// Un second adhérent sans adresse, et un troisième dont tous les chèques sont reçus.
		SubscriptionPaymentLib::receiveChecks(SubscriptionPaymentLib::getChecksToReceive($eSubscriptionReceived));

		$to = $this->remind($eProducer, ['hector@example.org', 'jules@example.org']);

		$this->assertEquals(['hector@example.org'], $to, 'la relance n\'écrit pas au seul adhérent du groupe qui a une adresse');

	}

	/**
	 * Un second clic le même jour ne relance personne, et le compte rendu le dit ; le lendemain, la
	 * relance repart.
	 */
	public function testTheReminderLeavesOutWhoWasRemindedToday(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Kenza', 'kenza@example.org', only: TRUE);

		if($eSubscription === NULL) {
			return;
		}

		$this->expectRefusedMail();

		$this->assertEquals(['kenza@example.org'], $this->remind($eProducer, ['kenza@example.org']), 'la première relance ne part pas');
		$this->assertEquals(\Clock::date(), substr(SubscriptionLib::getById($eSubscription['id'], ['checksRemindedAt'])['checksRemindedAt'], 0, 10), 'la relance n\'écrit pas sa date');

		$this->assertEquals([], $this->remind($eProducer, ['kenza@example.org']), 'un second clic le même jour relance encore');
		$this->assertEquals([0, 1], SubscriptionPaymentLib::remindChecks($this->producerForRemind($eProducer)), 'le compte rendu ne dit pas l\'adhérent sauté');

		$this->setClock(date('Y-m-d', strtotime(\Clock::date().' +1 day')));

		$this->assertEquals(['kenza@example.org'], $this->remind($eProducer, ['kenza@example.org']), 'la relance du lendemain ne part pas');

	}

	/**
	 * Le calendrier du contrat qui change garde l'échéance dont le chèque est reçu et celle reportée
	 * depuis une date passée, à leur date, à leur montant et avec leur marque, même quand leur date
	 * sort du calendrier : le producteur tient le chèque, et l'adhérent a été appelé pour ce montant.
	 */
	public function testACalendarChangeKeepsTheReceivedAndThePostponed(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Maël');

		if($eSubscription === NULL) {
			return;
		}

		// Reportée du 1er rang sur le 2e, puis le jour du 2e venu : reportée depuis une date passée.
		SubscriptionPaymentLib::postpone($this->payment($eSubscription, $dueDates[0]));
		$this->setClock($dueDates[1].' 12:00:00');

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[4])]));

		$marked = fn() => SubscriptionPayment::model()
			->select(['id', 'dueAt', 'postponedFrom', 'amount', 'checkReceivedAt'])
			->whereSubscription($eSubscription)
			->where('postponedFrom IS NOT NULL OR checkReceivedAt IS NOT NULL')
			->sort('id')
			->getCollection()
			->makeArray(fn(SubscriptionPayment $e) => [$e['id'], $e['dueAt'], $e['postponedFrom'], round((float)$e['amount'], 2), $e['checkReceivedAt']]);

		$before = $marked();

		$this->assertEquals(2, count($before), 'témoin : le décor n\'a pas une échéance reportée et une au chèque reçu');

		$eContract = ContractLib::getById(SubscriptionLib::getById($eSubscription['id'], ['contract'])['contract']['id'], Contract::getSelection());
		$eContract['paymentDates'] = array_values(array_diff($dueDates, [$dueDates[4], $dueDates[6]]));

		ContractLib::update($eContract, ['paymentDates']);

		$this->assertEquals($before, $marked(), 'le calendrier changé perd le chèque reçu ou le report');
		$this->assertEquals(1, SubscriptionPayment::model()->whereSubscription($eSubscription)->whereDueAt($dueDates[4])->count(), 'le calendrier changé pose une seconde échéance à la date du chèque reçu');

	}

	/**
	 * La résiliation à vide retire toutes les échéances non réglées, sauf celle dont le chèque est reçu, même
	 * d'avant le début : elle tombe à zéro, et son chèque se lit à rendre jusqu'à ce que le producteur le rende
	 * (décision du 21/12).
	 */
	public function testAnEmptyCancelLeavesTheReceivedCheckToGiveBack(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Nadia', dueBefore: TRUE);

		if($eSubscription === NULL) {
			return;
		}

		$dueBefore = self::dueBefore($dueDates);

		$this->setClock($dueBefore.' 12:00:00');

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueBefore)]));

		$this->assertEquals(1, SubscriptionPayment::model()->whereSubscription($eSubscription)->whereCheckReceivedAt('!=', NULL)->count(), 'témoin : le chèque de l\'échéance d\'avant le début n\'est pas reçu');

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		SubscriptionLib::cancel($eSubscriptionRead, ['endAt' => $eSubscriptionRead->getEndAtEmpty(), 'canceledReason' => 'zzTest à vide', 'canceledBy' => Subscription::PRODUCER, 'notify' => '0']);

		$cSubscriptionPayment = SubscriptionPaymentLib::getBySubscription($eSubscription);

		$this->assertEquals([$dueBefore], array_values($cSubscriptionPayment->getColumn('dueAt')), 'la résiliation à vide ne garde pas la seule échéance au chèque reçu');
		$this->assertEquals(0.0, round($cSubscriptionPayment->first()['amount'], 2), 'l\'échéance d\'une souscription résiliée à vide demande encore un montant');
		$this->assertTrue($cSubscriptionPayment->first()->isCheckToReturn(), 'le chèque reçu d\'une souscription résiliée à vide ne se lit pas à rendre');

	}

	/**
	 * Le pointage imprimé suit le filtre de la page : sur le chèque, il ne liste pas l'échéance réglée
	 * à un autre moyen. Sans filtre, ou sur un moyen que la date ne connait pas, il liste toute l'échéance.
	 */
	public function testThePointageFollowsTheMethodFilter(): void {

		[$eSubscription, $dueDates, $eProducer, $eSubscriptionOther] = $this->checkScene('Pauline', '', ['Quentin' => '']);

		if($eSubscription === NULL) {
			return;
		}

		$eSubscriptionPayment = $this->payment($eSubscription, $dueDates[0]);
		$eSubscriptionPaymentOther = $this->payment($eSubscriptionOther, $dueDates[0]);

		SubscriptionPaymentLib::pay($eSubscriptionPaymentOther, $this->methodCash());
		SubscriptionPaymentLib::receiveChecks(new \Collection([$eSubscriptionPayment['id'] => $eSubscriptionPayment]));

		$all = [$eSubscriptionPayment['id'], $eSubscriptionPaymentOther['id']];
		sort($all);

		$this->assertEquals($all, $this->pointageIds($eProducer, $dueDates[0], NULL), 'témoin : le pointage sans filtre ne liste pas toute l\'échéance');
		$this->assertEquals([$eSubscriptionPayment['id']], $this->pointageIds($eProducer, $dueDates[0], $this->methodCheck()), 'le pointage filtré sur le chèque liste l\'échéance réglée en espèces');
		$this->assertEquals([$eSubscriptionPaymentOther['id']], $this->pointageIds($eProducer, $dueDates[0], $this->methodCash()), 'le pointage filtré sur les espèces liste l\'échéance au chèque');
		$this->assertEquals($all, $this->pointageIds($eProducer, $dueDates[0], 999999999), 'un moyen étranger à la date filtre le pointage');

		// Le moyen retenu, que le document dit sous son titre : aucun sans filtre ni pour un moyen étranger.
		$this->assertEquals($this->methodCheck(), $this->pointageData($eProducer, $dueDates[0], $this->methodCheck())->eMethod['id'] ?? NULL, 'le pointage filtré ne reçoit pas le moyen retenu');
		$this->assertTrue($this->pointageData($eProducer, $dueDates[0], NULL)->eMethod->empty(), 'le pointage sans filtre reçoit un moyen');
		$this->assertTrue($this->pointageData($eProducer, $dueDates[0], 999999999)->eMethod->empty(), 'le pointage reçoit un moyen étranger à la date');

	}

	/** Mon espace range chaque échéance sous son état, et une échéance reportée à sa seule nouvelle date, qui dit d'où elle vient. */
	public function testTheSpaceShowsTheCheckStateAndThePostponedOnce(): void {

		[$eSubscription, $dueDates] = $this->checkScene('Léna', eUser: $this->getUser($this->userEmployee));

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[0]), $this->methodCash());
		SubscriptionPaymentLib::postpone($this->payment($eSubscription, $dueDates[1]));
		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[3])]));

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$groups = $this->dueGroups($this->renderRoute(ltrim(HomeUi::urlSpace($this->getStructure($this->amap), 'payment'), '/')));

		$this->assertEquals(['À venir' => 10, 'Chèques remis' => 1, 'Réglé' => 1], array_map(count(...), $groups), 'une échéance ne se lit pas une fois, sous son état');

		$postponed = array_values(array_filter($groups['À venir'], fn(string $row) => str_contains($row, 'Reportée du')));

		$this->assertEquals([1, TRUE], [count($postponed), str_starts_with($postponed[0] ?? '', \util\DateUi::numeric($dueDates[2], \util\DateUi::DATE))], 'l\'échéance reportée n\'est pas à sa nouvelle date');
		$this->assertTrue(str_starts_with($groups['Chèques remis'][0], \util\DateUi::numeric($dueDates[3], \util\DateUi::DATE)), 'le chèque remis n\'est pas celui de son échéance');
		$this->assertFalse(str_contains($groups['Réglé'][0], 'à remettre'), 'l\'échéance réglée aux espèces attend un chèque');

	}

	/**
	 * Le chèque par défaut d'un contrat à plusieurs moyens dit comment un règlement se note. L'adhérent, lui, peut
	 * régler en espèces, et un groupe qui compte ses chèques avant le premier le relance pour ce qu'il ne remettra pas.
	 */
	public function testSeveralMethodsWaitForAFirstCheck(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Nadia', eUser: $this->getUser($this->userEmployee));

		if($eSubscription === NULL) {
			return;
		}

		$this->assertStates($eProducer, $eSubscription, NULL, FALSE, 'avant tout chèque');

		// Réglée par chèque le jour même, sans que le producteur l'ait noté reçu d'avance.
		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[0]), $this->methodCheck());
		$this->assertStates($eProducer, $eSubscription, NULL, FALSE, 'après une échéance réglée par chèque');

		$id = $this->payment($eSubscription, $dueDates[4])['id'];
		$this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $id]);
		$this->assertStates($eProducer, $eSubscription, [10, 1, 500.0], TRUE, 'après un premier chèque reçu');

		$this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]);
		$this->assertStates($eProducer, $eSubscription, NULL, FALSE, 'après l\'annulation du seul chèque reçu');

	}

	/** Un chèque reçu puis déposé reste un chèque reçu : les autres échéances attendent encore les leurs. */
	public function testADepositedCheckKeepsTheOthersExpected(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Odile');

		if($eSubscription === NULL) {
			return;
		}

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($eSubscription, $dueDates[0])]));
		SubscriptionPaymentLib::pay($this->payment($eSubscription, $dueDates[0]), $this->methodCheck());

		$this->assertEquals([11, 0, 550.0], $this->checksRow($eProducer, $eSubscription), 'les échéances suivantes sortent du groupe quand le premier chèque est déposé');

	}

	/** Au chèque seul, rien d'autre ne peut venir : le groupe compte tout dès la signature. */
	public function testACheckOnlyContractExpectsThemAll(): void {

		[$eSubscription, , $eProducer] = $this->checkScene('Régine', only: TRUE, eUser: $this->getUser($this->userEmployee));

		if($eSubscription === NULL) {
			return;
		}

		$this->assertStates($eProducer, $eSubscription, [12, 0, 600.0], TRUE, 'au chèque seul');
		$this->assertFalse(str_contains($this->scheduled($eProducer), 'Chèques reçus pour toutes les échéances'), 'la roue redit le geste que le groupe porte');

	}

	/** Tous les chèques remis à la signature se notent d'un geste, depuis la roue d'une échéance, avant tout chèque reçu. */
	public function testTheWheelReceivesEveryCheckFromTheStart(): void {

		[$eSubscription, , $eProducer] = $this->checkScene('Thibault');

		if($eSubscription === NULL) {
			return;
		}

		$screen = $this->scheduled($eProducer);

		$this->assertTrue(str_contains($screen, 'Chèques reçus pour toutes les échéances'), 'la roue ne note qu\'un chèque à la fois');
		$this->assertTrue(str_contains($screen, 'Noter les 12 chèques reçus aujourd\'hui ?'), 'la question ne dit pas combien de chèques elle note');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doReceiveChecks', ['subscription' => $eSubscription['id']]), 'le geste refuse les chèques d\'un contrat à plusieurs moyens');

		$received = SubscriptionPayment::model()
			->whereSubscription($eSubscription)
			->whereCheckReceivedAt('!=', NULL)
			->count();

		$this->assertEquals(12, $received, 'le geste ne note pas les douze chèques');
		$this->assertFalse(str_contains($this->scheduled($eProducer), 'Chèques reçus pour toutes les échéances'), 'la roue propose encore des chèques tous reçus');

	}

	/**
	 * Le chèque d'une échéance à venir, réglée depuis en espèces, reste à rendre et montre sa date dès maintenant.
	 * Les échéances que d'autres adhérents ont à la même date se taisaient, sous un total à 0 €.
	 */
	public function testAKeptCheckShowsWhatItsDateStillAsks(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Lucie', others: ['Marius' => '', 'Nadège' => '']);

		if($eSubscription === NULL) {
			return;
		}

		// La quatrième, pour que la prochaine date à venir en soit une autre
		$eSubscriptionPayment = $this->payment($eSubscription, $dueDates[3]);

		$this->assertEquals(NULL, $this->groupOf($eProducer, $dueDates[3]), 'témoin : la quatrième date se montre sans chèque à rendre');

		$this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $eSubscriptionPayment['id']]);
		$this->executePage('amap/subscriptionPayment:doPay', ['id' => $eSubscriptionPayment['id'], 'method' => $this->methodCash()]);

		$group = $this->groupOf($eProducer, $dueDates[3]);

		$this->assertEquals([100.0, [$eSubscriptionPayment['id']], 2], [$group['total'], array_map(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['id'], $group['rows']), count($group['fold'])], 'la date d\'un chèque à rendre tait les échéances qui restent à y régler');

		// Le règlement noté depuis l'onglet redessine sa date, que l'écran ne montrait pas sans lui
		$eSubscriptionPaymentNext = $this->payment($eSubscription, $dueDates[5]);

		$data = new \stdClass();
		$this->executePageAction('amap/subscriptionPayment:doPay', ['id' => $eSubscriptionPaymentNext['id'], 'method' => $this->methodCash(), 'origin' => 'scheduled'], data: $data);

		$this->assertEquals([$dueDates[5], 100.0, 3], [$data->group['date'], $data->group['total'], count($data->group['fold'])], 'la date redessinée tait les échéances qui restent à y régler');

	}

	/** Une seule échéance reste à régler : son chèque se note d'un seul geste, sans son pluriel. */
	public function testTheWheelOfTheLastPaymentKeepsOneGesture(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Ulysse');

		if($eSubscription === NULL) {
			return;
		}

		foreach(array_slice($dueDates, 0, 11) as $dueAt) {
			SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($this->payment($eSubscription, $dueAt)['id']), $this->methodCash());
		}

		$screen = $this->scheduled($eProducer);

		$this->assertTrue(str_contains($screen, '>Chèque reçu</a>'), 'témoin : la roue ne note pas le chèque de la dernière échéance');
		$this->assertFalse(str_contains($screen, 'Chèques reçus pour toutes les échéances'), 'la roue de la dernière échéance propose deux fois le même geste');

	}

	/** Un contrat qui n'accepte pas le chèque n'en note aucun. */
	public function testNoCheckWithoutTheMethod(): void {

		[$eSubscription, , $eProducer] = $this->checkScene('Ursule');

		if($eSubscription === NULL) {
			return;
		}

		$this->tune($eSubscription['contract'], ['paymentMethods' => [$this->methodCash()], 'paymentMethodDefault' => new \payment\Method(['id' => $this->methodCash()])]);

		$this->assertEquals(NULL, $this->checksRow($eProducer, $eSubscription), 'le groupe attend un chèque que le contrat refuse');
		$this->assertFalse(str_contains($this->scheduled($eProducer), 'Chèque reçu'), 'la roue note un chèque que le contrat refuse');
		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::receiveCheck'], $this->executePage('amap/subscriptionPayment:doReceiveChecks', ['subscription' => $eSubscription['id']]), 'le geste note des chèques que le contrat refuse');

	}

	/** Le compte du bureau ne relance pas : la relance part du producteur, qui note les règlements. */
	public function testOnlyTheProducerReminds(): void {

		[$eSubscription, $dueDates, $eProducer] = $this->checkScene('Karim', 'karim@example.org');

		if($eSubscription === NULL) {
			return;
		}

		$this->connect(self::USER);

		$this->assertTrue(in_array($this->executePage('amap/subscriptionPayment:doRemindChecks', ['producer' => $eProducer['id']])[0], [\NotAllowedAction::class, \NotExistsAction::class], TRUE), 'le bureau relance les adhérents du producteur');
		$this->assertTrue(in_array($this->executePage('amap/subscriptionPayment:doReceiveChecks', ['subscription' => $eSubscription['id']])[0], [\NotAllowedAction::class, \NotExistsAction::class], TRUE), 'le bureau note les chèques reçus du producteur');

	}

	/**
	 * La souscription signée d'un adhérent, 600 € en 12 échéances de 50 €, au chèque par défaut, le
	 * producteur connecté, puis celles des adhérents de `$others` (prénom => adresse), signées avant
	 * que la date du jour passe à la première échéance, que le contrat n'accepte plus de souscription.
	 *
	 * @return array{?Subscription, string[], ?Producer, ...Subscription}
	 */
	private function checkScene(string $firstName, string $email = '', array $others = [], bool $dueBefore = FALSE, bool $only = FALSE, \user\User $eUser = new \user\User()): array {

		if(
			$this->assertFixtures() === FALSE or
			$this->assertDecorPresent($this->methodCheck() !== NULL, 'le chèque actif de la structure productrice') === FALSE
		) {
			return [NULL, [], NULL];
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$dueDates = [];

		foreach($cDistribution as $eDistribution) {
			$dueDates[] = $this->getDeliveryDate($eDistribution);
		}

		sort($dueDates);

		// Sans `build()` : le décor veut un état du contrat, que `ContractPaymentScheduleTest` éprouve
		// par la marche du règlement.
		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => $dueBefore ? [self::dueBefore($dueDates), ...$dueDates] : $dueDates,
			'paymentCounts' => [1, 6, 12],
			'paymentMethods' => $only ? [$this->methodCheck()] : [$this->methodCash(), $this->methodCheck()],
			'paymentMethodDefault' => new \payment\Method(['id' => $this->methodCheck()])
		]);

		$this->connect($this->userProducer);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $firstName, $eUser, $email), $eProduct, $ePoint, $cDistribution);

		$cSubscriptionOther = [];

		foreach($others as $firstNameOther => $emailOther) {
			$cSubscriptionOther[] = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $firstNameOther, email: $emailOther), $eProduct, $ePoint, $cDistribution);
		}

		$this->setClock($dueDates[0].' 12:00:00');

		return [$eSubscription, $dueDates, $this->producer($eContract), ...$cSubscriptionOther];

	}

	/** Ce que dit le bouton qui note ensemble les chèques d'une souscription, sur sa fiche chez le producteur. */
	private function receiveButtons(Subscription $eSubscription): array {

		$labels = [];
		$document = \Dom\HTMLDocument::createFromString($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), LIBXML_NOERROR);

		foreach($document->querySelectorAll('.btn[data-ajax$="subscriptionPayment:doReceiveChecks"]') as $button) {
			$labels[] = trim($button->textContent);
		}

		return $labels;

	}

	/**
	 * Le rang du groupe « Chèques à remettre », puis ce que disent des échéances à venir la fiche du producteur,
	 * celle de l'adhérent et son onglet Règlements, selon que des chèques sont attendus (`$expected`).
	 */
	private function assertStates(Producer $eProducer, Subscription $eSubscription, ?array $row, bool $expected, string $when): void {

		$this->assertEquals($row, $this->checksRow($eProducer, $eSubscription), $when.', le groupe ne compte pas les bons chèques');

		// Le producteur a le geste qui note les chèques, l'adhérent lit qu'il en a à remettre.
		$this->assertEquals($expected, str_contains($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE), 'subscriptionPayment:doReceiveChecks'), $when.', la fiche du producteur offre « Noter les chèques reçus » à contretemps');

		$screens = ['la fiche de l\'adhérent' => $this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), FALSE)];

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$screens['l\'onglet Règlements de l\'adhérent'] = $this->renderRoute(ltrim(HomeUi::urlSpace($this->getStructure($this->amap), 'payment'), '/'));

		$this->connect($this->userProducer);
		$this->forgetSeed();

		foreach($screens as $name => $screen) {
			$this->assertEquals($expected, preg_match('/chèques? à remettre/iu', $screen) === 1, $when.', '.$name.' se trompe sur les chèques à remettre');
		}

	}

	/** Le groupe de cette date dans l'onglet Règlements du producteur, `NULL` quand il ne la montre pas. */
	private function groupOf(Producer $eProducer, string $date): ?array {

		$this->connect($this->userProducer);

		$eProducerRead = ProducerLib::getById($eProducer['id']);

		WalletLib::fillByProducer($eProducerRead);

		return array_find(SubscriptionPaymentLib::getModesByProducer($eProducerRead, FALSE)['scheduled']['groups'], fn(array $group) => $group['date'] === $date);

	}

	/** L'onglet Règlements du producteur, sur ses échéances. */
	private function scheduled(Producer $eProducer): string {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		return html_entity_decode($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=scheduled'), ENT_QUOTES);

	}

	/** Le chèque de la structure productrice, `NULL` s'il n'est pas actif. */
	private function methodCheck(): ?int {

		$eMethod = $this->inStructure($this->getStructure($this->structureFirst), fn() => \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), \payment\MethodLib::CHECK));

		return ($eMethod->notEmpty() and $eMethod['status'] === \payment\Method::ACTIVE) ? $eMethod['id'] : NULL;

	}

	/**
	 * Les échéances que la route distante du pointage (`subscriptionPayment:getPdf`) prépare, appelée sur
	 * l'adresse que `PdfLib::build()` signe, comme `pdfAction()` pour la feuille de distribution.
	 */
	private function pointageIds(Producer $eProducer, string $date, ?int $method): array {

		$ids = $this->pointageData($eProducer, $date, $method)->cSubscriptionPayment->getIds();
		sort($ids);

		return $ids;

	}

	/** Ce que la route distante du pointage passe à sa vue. */
	private function pointageData(Producer $eProducer, string $date, ?int $method): \stdClass {

		$url = \Lime::signRemote('selling', '/amap/subscriptionPayment:getPdf?id='.$eProducer['id'].'&date='.$date.($method === NULL ? '' : '&method='.$method));

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
		$_SERVER['REQUEST_URI'] = $url;

		try {
			$action = $this->executePageAction('amap/subscriptionPayment:getPdf', $get, 'GET');
		} finally {
			$_SERVER['REQUEST_URI'] = $requestUri;
		}

		$this->assertTrue($action instanceof \ViewAction, 'la route distante ne rend pas le pointage');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** L'échéance d'avant le début du décor, une semaine avant la première distribution. */
	private static function dueBefore(array $dueDates): string {
		return date('Y-m-d', strtotime($dueDates[0].' -7 days'));
	}

	/** L'échéance de la souscription à cette date, lue comme la note la lit, vide si elle n'en a pas. */
	private function payment(Subscription $eSubscription, string $dueAt): SubscriptionPayment {

		$id = SubscriptionPayment::model()
			->whereSubscription($eSubscription)
			->whereDueAt($dueAt)
			->getValue('id');

		return ($id === NULL) ? new SubscriptionPayment() : SubscriptionPaymentLib::getForPay($id);

	}

	/** Le rang de la souscription dans le groupe « Chèques à remettre » : à remettre, reçus, montant ; `NULL` hors du groupe. */
	private function checksRow(Producer $eProducer, Subscription $eSubscription): ?array {

		WalletLib::fillByProducer($eProducer);

		foreach(SubscriptionPaymentLib::getChecksByProducer($eProducer)['rows'] as $row) {
			if($row['eSubscription']->is($eSubscription)) {
				return [$row['remaining'], $row['received'], $row['amount']];
			}
		}

		return NULL;

	}

	/** Le geste du panneau « Changer de règlement », posté par le producteur comme le navigateur le poste. */
	private function changeCount(Subscription $eSubscription, int $paymentCount): array {

		return $this->executePage('amap/subscription:doUpdatePayment', [
			'id' => $eSubscription['id'],
			'paymentMode' => '',
			'invoicing' => '',
			'paymentCount' => (string)$paymentCount,
			'side' => Subscription::PRODUCER
		]);

	}

	/** Le montant de chaque échéance qui en demande un. */
	private function amounts(Subscription $eSubscription): array {
		return array_values(SubscriptionPaymentLib::findDue(SubscriptionPaymentLib::getBySubscription($eSubscription))->getColumn('amount'));
	}

	/**
	 * « Relancer » par la page, et les adresses qui ont reçu un e-mail. En dev, un e-mail ne
	 * s'enregistre que si son adresse est dans `MailSetting::$devSendOnly`, puis il part chez le
	 * fournisseur : les adresses du cas y sont mises et les requêtes HTTP fermées, comme dans
	 * `MembershipRequestCollectionTest::setUp()`. L'e-mail s'enregistre, le fournisseur n'est jamais appelé.
	 */
	private function remind(Producer $eProducer, array $addresses): array {

		$emailBefore = $this->lastEmail();

		$devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = $addresses;
		\util\CurlLib::setLocked(TRUE);

		try {
			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doRemindChecks', ['producer' => $eProducer['id']]), 'la relance ne part pas');
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $devSendOnly;
		}

		return \mail\Email::model()
			->select(['to'])
			->whereId('>', $emailBefore)
			->getColumn('to');

	}

	/** Le rattachement tel que la page de la relance le passe à la Lib. */
	private function producerForRemind(Producer $eProducer): Producer {

		$eProducerRead = ProducerLib::getMemorizedByProducer(\structure\StructureLib::getById($eProducer['producer']['id']))->get($eProducer['id']);

		WalletLib::fillByProducer($eProducerRead);

		return $eProducerRead;

	}

	private function lastEmail(): int {
		return (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];
	}

}
?>
