<?php
namespace amap;

/**
 * Une distribution vide se supprime au lieu de s'annuler (décidé le 2026-12-28).
 *
 * Ce qui s'y prouve :
 * 1. ce qui retient une distribution : un producteur qui la livre, à qui elle est proposée ou qui l'a reportée, un
 *    panier reporté sur elle, une demande de changement qui en part, une vente même annulée, et ses permanences une
 *    fois passée ; une livraison refusée ou annulée ne la retient pas ;
 * 2. la suppression emporte ses permanences et leurs inscrits, les exclusions de contrat, les contenus de panier, les
 *    livraisons refusées et sa date de boutique, et la même date se repose ;
 * 3. ses inscrits reçoivent un e-mail, une seule fois : l'annulation d'avant les a déjà prévenus ;
 * 4. une sélection mêlée supprime les vides et annule les autres d'un seul geste, que l'écran annonce, et rien ne
 *    s'écrit quand l'une d'elles n'est plus vide ou qu'une annulation se refuse ;
 * 5. l'écran des distributions, la feuille et le panneau de la date disent « Supprimer la distribution » ;
 * 6. le producteur dont le panneau montrait encore la date ne la reçoit pas après sa suppression ;
 * 7. deux adhérents qui alternent gardent leur tour quand une date vide part, puis quand elle se repose ;
 * 8. une distribution passée que livre un contrat archivé ne se supprime pas ;
 * 9. sur deux connexions, la suppression attend le geste en cours sur l'AMAP, et un poste de permanence, posé seul ou en
 *    série, attend la suppression en cours, une méthode par course, la transaction du test gardant ses verrous ; quand la
 *    suppression est validée pendant l'attente, aucun poste ne reste sur la date partie.
 *
 * Décor : `SubscriptionFixtureTest`, une saison dont le producteur du contrat lâche les dates vides.
 *
 * Lancement : dev/test package=amap file=DistributionDelete
 */
class DistributionDeleteTest extends SubscriptionFixtureTest {

	private array $devSendOnly = [];

	public function init(): void {

		parent::init();

		$this->seedRace();

	}

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testTheDistributionGoesWithAllItHolds(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , , $cDistribution] = $this->emptyScene(3);

		$eDistribution = $this->nth($cDistribution, 3);
		$eDate = $eDistribution['shopDate'];

		$eDuty = $this->duty($eDistribution, 2);
		$this->signup($eDuty, $this->customer($eStructureAmap, 'Hugo', email: 'zztest.hugo@example.org'));

		$eContractExclusion = new ContractExclusion(['contract' => $eContract, 'distribution' => $eDistribution]);
		ContractExclusionLib::create($eContractExclusion);

		$this->holding($eContract, $eDistribution, DistributionHolder::REFUSED);

		DistributionContentLib::create(new DistributionContent([
			'distribution' => $eDistribution,
			'contractProduct' => ContractProduct::model()->select(['id'])->whereContract($eContract)->get(),
			'content' => 'Contenu du panier'
		]));

		// Comme le bouton d'une seule date : ni l'un ni l'autre n'est une liste.
		$this->assertEquals(
			[\RedirectAction::class, '/ferme/'.$this->amap.'/distributions?success='.urlencode('amap\Distribution::deleted'), 'HTTP/1.1 302 Found'],
			$this->actionOutcome('amap/distribution:doCancelCollection', ['ids' => (string)$eDistribution['id'], 'empty' => (string)$eDistribution['id'], 'origin' => 'list']),
			'la distribution vide ne se supprime pas'
		);

		$this->assertEquals(
			[FALSE, FALSE, FALSE, FALSE, FALSE, FALSE, FALSE],
			[
				$this->exists($eDistribution),
				\shop\Date::model()->whereId($eDate)->exists(),
				Duty::model()->whereDistribution($eDistribution)->exists(),
				Volunteer::model()->whereDuty($eDuty)->exists(),
				ContractExclusion::model()->whereDistribution($eDistribution)->exists(),
				DistributionHolder::model()->whereDistribution($eDistribution)->exists(),
				DistributionContent::model()->whereDistribution($eDistribution)->exists()
			],
			'il reste une trace de la distribution : elle, sa date de boutique, ses postes, ses inscrits, ses exclusions, ses livraisons, ses contenus'
		);

		$this->assertEquals([], \shop\DateLib::getOccupiedByShop($eDate['shop'], [$eDate['deliveryDate']]), 'le jour reste occupé, la même date ne se repose pas');

	}

	/** Une page restée ouverte sur une date que quelqu'un vient de supprimer. */
	public function testADateAlreadyDeletedSaysWhy(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , , , $cDistribution] = $this->emptyScene(3);

		$eDistribution = $this->nth($cDistribution, 3);
		$held = $this->nth($cDistribution, 2)['id'];

		DistributionLib::deleteEmptyCollection($this->read($cDistribution, 3));

		foreach([[$eDistribution['id']], [$eDistribution['id'], $held], [$held, $eDistribution['id']]] as $ids) {
			$this->assertEquals([\FailAction::class, 'amap\Distribution::cancel.changed'], $this->executePage('amap/distribution:doCancelCollection', ['ids' => $ids]), 'la date disparue se tait');
		}

		$this->assertEquals(Distribution::ACTIVE, DistributionLib::getById($held)['status'], 'le refus annule l\'autre date');

		$refusal = NULL;

		try {
			DutyLib::create(new Duty(['distribution' => $eDistribution, 'name' => 'Accueil', 'places' => 1]));
		} catch(\FailAction $action) {
			$refusal = $action;
		}

		$this->assertTrue($refusal !== NULL, 'un poste s\'ajoute à une distribution disparue');
		$this->assertFalse(Duty::model()->whereDistribution($eDistribution)->exists(), 'le poste reste sans distribution');

	}

	public function testWhatHoldsADistribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->emptyScene(3, 4);

		$eDistribution = $this->nth($cDistribution, 3);

		$this->assertTrue($this->isEmpty($eDistribution), 'témoin : la date sans producteur ni vente n\'est pas vide');
		$this->assertFalse($this->isEmpty($this->nth($cDistribution, 2)), 'une date que son producteur livre est vide');

		foreach([
			DistributionHolder::ACTIVE => FALSE,
			DistributionHolder::PROPOSED => FALSE,
			DistributionHolder::POSTPONED => FALSE,
			DistributionHolder::CANCELED => TRUE,
			DistributionHolder::REFUSED => TRUE
		] as $status => $expected) {
			$this->holding($eContract, $eDistribution, $status);
			$this->assertEquals($expected, $this->isEmpty($eDistribution), 'livraison '.$status);
		}

		DistributionHolder::model()->whereDistribution($eDistribution)->delete();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution, array_values(array_diff($cDistribution->getIds(), [$eDistribution['id'], $this->nth($cDistribution, 4)['id']])));

		// En direct : seul compte ici qu'une ligne nomme la date, et non le geste qui la reporte.
		$eSubscriptionDistribution = SubscriptionDistribution::model()->select(['id'])->whereSubscription($eSubscription)->get();

		SubscriptionDistribution::model()->update($eSubscriptionDistribution, ['postponedTo' => $eDistribution]);
		$this->assertFalse($this->isEmpty($eDistribution), 'un panier reporté sur la date ne la retient pas');

		SubscriptionDistribution::model()->update($eSubscriptionDistribution, ['postponedTo' => NULL]);
		$this->assertTrue($this->isEmpty($eDistribution), 'témoin : le panier rendu, la date n\'est pas vide');

		$eSale = \selling\Sale::model()->select(['id'])->whereShopDate(NULL)->get();

		if($this->assertDecorPresent($eSale->notEmpty(), 'une vente hors boutique')) {
			\selling\Sale::model()->update($eSale, ['shopDate' => $eDistribution['shopDate'], 'preparationStatus' => \selling\Sale::CANCELED]);
			$this->assertFalse($this->isEmpty($eDistribution), 'une vente annulée ne retient pas la date');
		}

		$eDistributionPast = $this->nth($cDistribution, 4);

		$this->duty($eDistributionPast, 1);
		$this->assertTrue($this->isEmpty($eDistributionPast), 'une permanence à venir retient la date');

		$this->backdate($eDistributionPast, 7);
		$this->assertFalse($this->isEmpty(DistributionLib::getById($eDistributionPast['id'])), 'une date passée qui a eu une permanence est vide');

	}

	public function testTheVolunteersAreToldOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , , $cDistribution] = $this->emptyScene(3, 4);

		$eCustomer = $this->customer($eStructureAmap, 'Hugo', email: 'zztest.hugo@example.org');

		foreach([3, 4] as $position) {
			$this->signup($this->duty($this->nth($cDistribution, $position), 1), $eCustomer);
		}

		$this->assertEquals(1, DistributionLib::deleteEmptyCollection($this->read($cDistribution, 3)), 'la personne inscrite n\'est pas prévenue');

		$this->assertEquals(1, DistributionLib::cancelCollection($this->read($cDistribution, 4)), 'témoin : l\'annulation ne prévient pas la personne inscrite');
		$this->assertEquals(0, DistributionLib::deleteEmptyCollection($this->read($cDistribution, 4)), 'la personne déjà prévenue de l\'annulation l\'est encore');

		$this->assertFalse($this->exists($this->nth($cDistribution, 4)), 'une distribution vide déjà annulée ne se supprime pas');

	}

	public function testAMixedSelectionDeletesAndCancels(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , , , $cDistribution] = $this->emptyScene(3, 4);

		$held = $this->nth($cDistribution, 2)['id'];
		$empty = [$this->nth($cDistribution, 3)['id'], $this->nth($cDistribution, 4)['id']];
		$ids = [$held, ...$empty];

		$data = $this->viewData('amap/distribution:cancelCollection', ['ids' => $ids]);

		$this->assertEquals([[$held], $empty], [array_values($data->c->getIds()), array_values($data->cDistributionEmpty->getIds())], 'le panneau ne sépare pas les dates vides');

		$panel = new DistributionUi()->cancelCollection($data->c, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing, $data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->origin, FALSE, $data->cCustomerOrderNotified, $data->cDistributionEmpty);

		$this->assertTrue(str_contains($panel->title, 'Annuler 1 distribution et en supprimer 2'), 'le panneau ne dit pas combien de dates s\'annulent et se suppriment : '.$panel->title);
		$this->assertEquals(2, substr_count($panel->body, 'name="empty[]"'), 'le formulaire ne nomme pas les dates à supprimer');

		$this->assertEquals(
			[\ReloadAction::class, 'Distribution::removedCollection', NULL],
			$this->actionOutcome('amap/distribution:doCancelCollection', ['ids' => $ids, 'empty' => $empty, 'notify' => 0]),
			'la sélection mêlée se refuse'
		);

		$this->assertEquals(Distribution::CANCELED, DistributionLib::getById($held)['status'], 'la date livrée n\'est pas annulée');
		$this->assertEquals([], DistributionLib::getByIds($empty)->getIds(), 'les dates vides ne sont pas supprimées');

	}

	public function testASelectionOfEmptyDatesIsDeleted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , , , $cDistribution] = $this->emptyScene(3, 4);

		$ids = [$this->nth($cDistribution, 3)['id'], $this->nth($cDistribution, 4)['id']];

		foreach([$ids, [$ids[0]]] as $selected) {

			$data = $this->viewData('amap/distribution:cancelCollection', ['ids' => $selected]);

			$panel = new DistributionUi()->cancelCollection($data->c, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing, $data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->origin, FALSE, $data->cCustomerOrderNotified, $data->cDistributionEmpty);

			$this->assertTrue(str_contains($panel->title, 'Supprimer '.count($selected).' distribution'), 'le panneau n\'annonce pas la suppression : '.$panel->title);
			$this->assertEquals([count($selected), count($selected)], [substr_count($panel->body, 'name="ids[]"'), substr_count($panel->body, 'name="empty[]"')], 'le formulaire ne porte pas les dates à supprimer');

		}

		$this->assertEquals(
			[\ReloadAction::class, 'Distribution::deletedCollection', NULL],
			$this->actionOutcome('amap/distribution:doCancelCollection', ['ids' => $ids, 'empty' => $ids]),
			'la sélection de dates vides ne se supprime pas'
		);

		$this->assertEquals([], DistributionLib::getByIds($ids)->getIds(), 'les dates vides ne sont pas supprimées');

	}

	public function testNothingIsWrittenWhenADateIsNoLongerEmpty(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , $cDistribution] = $this->emptyScene(3, 4);

		$held = $this->nth($cDistribution, 2)['id'];
		$empty = [$this->nth($cDistribution, 3)['id'], $this->nth($cDistribution, 4)['id']];

		$this->holding($eContract, $this->nth($cDistribution, 4), DistributionHolder::ACTIVE);

		foreach([[$held, ...$empty], $empty] as $ids) {

			$states = \ModuleModel::getTransactionStates();

			$this->assertEquals([\FailAction::class, 'Distribution::delete.changed'], $this->executePage('amap/distribution:doCancelCollection', ['ids' => $ids, 'empty' => $empty]), 'une date qui n\'est plus vide se supprime');
			$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'le refus laisse une transaction ouverte');
			$this->assertEquals([Distribution::ACTIVE, TRUE, TRUE], [DistributionLib::getById($held)['status'], $this->exists($this->nth($cDistribution, 3)), $this->exists($this->nth($cDistribution, 4))], 'le refus laisse la moitié du geste');

		}

	}

	public function testTheScreensOfferToDelete(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , , $cDistribution] = $this->emptyScene(0);

		foreach([0 => TRUE, 1 => FALSE] as $position => $expected) {

			$id = $this->nth($cDistribution, $position)['id'];

			$data = $this->viewData('amap/distribution:update', ['id' => $id]);
			$this->assertEquals($expected, str_contains(new DistributionUi()->update($data->e)->footer, 'Supprimer la distribution'), 'panneau de la date '.$position);

			$data = $this->viewData('ferme/'.$eStructureAmap['id'].'/distributions/'.$id.'/feuille');
			$this->assertEquals($expected, $data->eDistribution->assertDelete(), 'feuille de la date '.$position);

		}

		$data = $this->viewData('ferme/'.$eStructureAmap['id'].'/distributions');

		$this->assertEquals([$this->nth($cDistribution, 0)['id']], array_values($data->cDistributionShown->find(fn(Distribution $e) => $e->assertDelete())->getIds()), 'l\'écran des distributions n\'offre pas de supprimer la seule date vide');

	}

	public function testTheProducerDoesNotTakeADeletedDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , $cDistribution] = $this->emptyScene(3);

		$eDistribution = $this->nth($cDistribution, 3);

		DistributionLib::deleteEmptyCollection($this->read($cDistribution, 3));

		// Le panneau du producteur, ouvert avant la suppression, poste encore la date.
		$this->hold($this->producer($eContract), $cDistribution, ...array_values(iterator_to_array($cDistribution)));

		$this->assertFalse(DistributionHolder::model()->whereDistribution($eDistribution)->exists(), 'une livraison nomme une distribution disparue');

	}

	/** L'alternance se compte sur les dates de la souscription : une date vide n'en est pas, ni celle qui se repose. */
	public function testTheTurnsHoldWhenAnEmptyDateGoesAndComesBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->emptyScene(3);

		$eDistribution = $this->nth($cDistribution, 3);
		$kept = $cDistribution->find(fn(Distribution $e) => $e->is($eDistribution) === FALSE);

		$this->connect($this->userProducer);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution, array_values($kept->getIds()));

		$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $this->customer($eStructureAmap, 'Basile')['id'], 'secondPickup' => Subscription::ALTERNATE]);

		$turns = $this->turns($eSubscription, $kept);

		$this->assertEquals(2, count(array_unique($turns)), 'témoin : les deux adhérents n\'alternent pas');

		$date = $this->getDeliveryDate($eDistribution);

		$this->connect(self::USER);
		DistributionLib::deleteEmptyCollection($this->read($cDistribution, 3));

		$this->assertEquals($turns, $this->turns($eSubscription, $kept), 'la date supprimée change qui retire les paniers');

		$cDistributionCreated = DistributionLib::createCollection($eStructureAmap, $this->prepare($eStructureAmap, $this->shop($eStructureAmap), $date, $date, [$date]));

		if($this->assertEquals(1, $cDistributionCreated->count(), 'la même date ne se repose pas') === FALSE) {
			return;
		}

		$this->assertTrue($cDistributionCreated->first()->is($eDistribution) === FALSE, 'témoin : la date reposée a gardé son identifiant');

		$cDistributionHeld = DistributionLib::getByAmap($eStructureAmap);
		$this->hold($this->producer($eContract), $cDistributionHeld, ...array_values(iterator_to_array($cDistributionHeld)));

		$this->assertTrue(DistributionHolder::model()->whereDistribution($cDistributionCreated->first())->exists(), 'témoin : le producteur ne livre pas la date reposée');

		$this->assertEquals($turns, $this->turns($eSubscription, $kept), 'la date reposée et livrée change qui retire les paniers');

	}

	public function testAPastDateOfAnArchivedContractStays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , $cDistribution] = $this->emptyScene();

		$eDistribution = $this->nth($cDistribution, 0);

		$this->holding($eContract, $eDistribution, DistributionHolder::CANCELED);
		$this->backdate($eDistribution, 7);
		$this->movePeriod($eContract, $this->day(-30), $this->day(60));

		$id = $eDistribution['id'];

		$this->assertTrue($this->isEmpty(DistributionLib::getById($id)), 'témoin : la date passée n\'est pas vide');

		// En direct, l'archivage étant le geste d'un écran que ce test ne juge pas.
		Contract::model()->update($eContract, ['status' => Contract::ARCHIVED]);

		$this->assertEquals([\FailAction::class, 'amap\Distribution::contractArchived'], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$id], 'empty' => [$id]]), 'une date du bilan d\'un contrat archivé se supprime');
		$this->assertTrue($this->exists($eDistribution), 'le refus supprime la date');

	}

	public function testTheDeletionWaitsForAnotherGesture(): void {

		$eDistribution = $this->raceDistribution();

		if($eDistribution->empty()) {
			return;
		}

		// La date du décor des courses a un producteur : la suppression attend, relit et se refuse sans rien écrire.
		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure(["id" => '.$this->raceAmap.']));',
			fn() => DistributionLib::deleteEmptyCollection(new \Collection([$eDistribution['id'] => $eDistribution])),
			'la suppression n\'attend pas le geste en cours sur l\'AMAP'
		);

		$this->assertTrue($this->exists($eDistribution), 'la date tenue par un producteur est supprimée');

	}

	public function testATurnWaitsForTheDeletion(): void {

		$eDistribution = $this->raceDistribution();

		if($eDistribution->empty()) {
			return;
		}

		$this->assertWaitsForTheLock(
			$this->raceDeletion($eDistribution),
			fn() => $this->duty($eDistribution, 1),
			'un poste de permanence se pose sans attendre la suppression de sa date'
		);

	}

	public function testTheTurnsOfAnAmapWaitForTheDeletion(): void {

		$eDistribution = $this->raceDistribution();

		if($eDistribution->empty()) {
			return;
		}

		$this->assertWaitsForTheLock(
			$this->raceDeletion($eDistribution),
			fn() => DutyLib::synchronizeUpcoming(new \Collection([$eDistribution['id'] => $eDistribution]), []),
			'les postes de l\'AMAP se posent sans attendre la suppression en cours'
		);

	}

	public function testNoTurnIsLeftOnADateDeletedMeanwhile(): void {

		$gestures = [
			'seul' => fn(Distribution $e) => $this->throws(fn() => $this->duty($e, 1)),
			'en série' => fn(Distribution $e) => DutyLib::synchronizeUpcoming(new \Collection([$e['id'] => $e]), [['name' => 'Accueil', 'places' => 1, 'point' => NULL]])
		];

		foreach($gestures as $name => $gesture) {

			if($this->assertRace() === FALSE) {
				return;
			}

			[$exists, $duties, $released, $done] = $this->outsideTestTransaction(fn() => $this->deletedMeanwhile($gesture));

			$this->assertTrue($released > 0 and $done >= $released, 'le poste posé '.$name.' n\'attend pas la suppression');
			$this->assertFalse($exists, 'le processus à part n\'a pas supprimé la date');
			$this->assertEquals(0, $duties, 'le poste posé '.$name.' reste sans sa date');

		}

	}

	/** Une date vide validée, qu'un processus à part supprime pour de bon pendant que `$gesture` attend. Rien n'en reste en base. */
	private function deletedMeanwhile(\Closure $gesture): array {

		$eDistribution = $this->raceEmptyDistribution();

		try {

			$process = $this->spawnRace(
				'\\amap\\Distribution::model()->beginTransaction();'
				.'$c = \\amap\\DistributionLib::getByIds(['.$eDistribution['id'].'], index: "id");'
				.'\\amap\\DistributionLib::lockAmap($c->first()["amap"]);'
				.'\\amap\\DistributionLib::deleteEmptyCollection($c);'
				.'echo "LOCKED\\n";'
				.'sleep(2);'
				.'echo "RELEASED:", microtime(TRUE), "\\n";'
				.'\\amap\\Distribution::model()->commit();'
			);

			$locked = fgets($process[1][1]);

			if($locked === "LOCKED\n") {
				$gesture($eDistribution);
			}

			$done = microtime(TRUE);
			$output = $locked.$this->finishRace($process);

			preg_match('/RELEASED:([0-9.]+)/', $output, $match);

			return [
				$this->exists($eDistribution),
				Duty::model()->whereDistribution($eDistribution)->count(),
				(float)($match[1] ?? 0),
				$done
			];

		} finally {

			Duty::model()->whereDistribution($eDistribution)->delete();

			if($this->exists($eDistribution)) {
				DistributionLib::deleteEmptyCollection(new \Collection([$eDistribution['id'] => $eDistribution]));
			}

		}

	}

	/** Une date que personne ne livre, posée au-delà de celles du décor des courses. */
	private function raceEmptyDistribution(): Distribution {

		$eStructureAmap = $this->getStructure($this->raceAmap);

		$this->openStructure($eStructureAmap);

		$start = new \DateTimeImmutable(\Clock::date())->modify('+3 years')->format('Y-m-d');
		$end = new \DateTimeImmutable($start)->modify('+1 month')->format('Y-m-d');

		$cDate = $this->prepare($eStructureAmap, $this->shop($eStructureAmap), $start, $end, [$this->thursdaysBetween($start, $end)[0]]);

		return DistributionLib::getByIds(DistributionLib::createCollection($eStructureAmap, $cDate)->getIds())->first();

	}

	/** Une date du décor des courses, que le processus à part voit validée. */
	private function raceDistribution(): Distribution {

		if($this->assertRace() === FALSE) {
			return new Distribution();
		}

		$id = Distribution::model()
			->whereAmap($this->raceAmap)
			->sort(['id' => SORT_ASC])
			->getValue('id');

		if($this->assertDecorPresent($id !== NULL, 'une distribution de l\'AMAP des courses') === FALSE) {
			return new Distribution();
		}

		return DistributionLib::getByIds([$id])->first();

	}

	/** Les verrous que la suppression prend d'abord, tenus par le processus à part. */
	private function raceDeletion(Distribution $eDistribution): string {
		return '\\amap\\DistributionLib::lockForCancelCollection(new \\Collection(), cDistributionEmpty: \\amap\\DistributionLib::getByIds(['.$eDistribution['id'].']));';
	}

	/** La saison du contrat, dont le producteur ne tient pas les dates de ces rangs, jouée au nom du bureau. */
	private function emptyScene(int ...$ranks): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$distributionsHeld = [];

		foreach(range(0, $cDistribution->count() - 1) as $rank) {
			if(in_array($rank, $ranks, TRUE) === FALSE) {
				$distributionsHeld[] = $this->nth($cDistribution, $rank);
			}
		}

		$this->hold($this->producer($eContract), $cDistribution, ...$distributionsHeld);

		$this->connect(self::USER);

		return [$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution];

	}

	/** La livraison du producteur ce jour-là, dans cet état. En direct : `DistributionHolderTest` éprouve qui propose et qui accepte. */
	private function holding(Contract $eContract, Distribution $eDistribution, string $status): void {

		DistributionHolder::model()
			->whereDistribution($eDistribution)
			->whereProducer($eContract['producer'])
			->delete();

		$eDistributionHolder = new DistributionHolder([
			'distribution' => $eDistribution,
			'producer' => $eContract['producer'],
			'status' => $status
		]);

		DistributionHolder::model()->insert($eDistributionHolder);

	}

	private function isEmpty(Distribution $eDistribution): bool {

		DistributionLib::fillEmpty(new \Collection([$eDistribution['id'] => $eDistribution]));

		return $eDistribution->acceptDelete();

	}

	private function exists(Distribution $eDistribution): bool {
		return Distribution::model()->whereId($eDistribution['id'])->exists();
	}

	private function read(\Collection $cDistribution, int ...$ranks): \Collection {
		return DistributionLib::getByIds(array_map(fn(int $rank) => $this->nth($cDistribution, $rank)['id'], $ranks), index: 'id');
	}

	/** Qui retire le panier de chaque date, par distribution. */
	private function turns(Subscription $eSubscription, \Collection $cDistribution): array {

		$eSubscription = SubscriptionLib::getById($eSubscription['id']);

		SubscriptionDistributionLib::fillPickupDates(new \Collection([$eSubscription['id'] => $eSubscription]));

		$turns = [];

		foreach($cDistribution as $eDistribution) {
			$turns[$eDistribution['id']] = $eSubscription->getPickupCustomers($this->getDeliveryDate($eDistribution))->first()['id'];
		}

		return $turns;

	}

	private function duty(Distribution $eDistribution, int $places): Duty {

		$eDuty = new Duty([
			'distribution' => $eDistribution,
			'name' => 'Accueil',
			'places' => $places
		]);

		DutyLib::create($eDuty);

		return DutyLib::getById($eDuty['id']);

	}

	private function signup(Duty $eDuty, \selling\Customer $eCustomer): void {

		$eVolunteer = VolunteerLib::getNew($eDuty);
		$eVolunteer['customer'] = $eCustomer;

		VolunteerLib::create($eVolunteer);

	}

}
?>
