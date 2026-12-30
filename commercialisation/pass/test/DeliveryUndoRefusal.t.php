<?php
namespace pass;

/**
 * Une livraison faite qui ne repasse pas à Confirmé n'a pas de menu sur la page de sa date, ni de geste au glissé du
 * téléphone : son exercice est clos, son abonnement a été résilié après elle, le client l'a renouvelé, sa fiche est passée
 * professionnelle, ou sa cagnotte est désactivée. La fiche que la ligne ouvre en dit la raison.
 *
 * Le panneau « Corriger une livraison » l'éteint de même quand il corrige encore la date. Sur la fiche, « Corriger », qui ouvre
 * ce panneau depuis la ligne de la livraison, s'éteint avec sa raison quand elle n'y a plus de geste.
 *
 * Chaque cas part d'une livraison que le geste accepte, dont le bouton mène au panneau sans rien dire, et n'ajoute que ce
 * qui le ferme.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026 et sont livrés le jeudi 10 décembre, d'une offre de deux livraisons
 * à 30 €, ou d'une seule pour celui qui renouvelle.
 *
 * Lancement : dev/test package=pass file=DeliveryUndoRefusal
 */
class DeliveryUndoRefusalTest extends DeliveryDateFixtureTest {

	const SUBSCRIBED = '2026-11-29';

	// La clôture de l'exercice 2025 de la structure du décor
	const CLOSED = '2025-12-20';

	public function testFrozen(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::CLOSED, \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->isClosed(), 'la structure '.static::STRUCTURE.' porte un exercice clos le '.self::CLOSED) === FALSE) {
			return;
		}

		$eDelivery = $this->done($this->subscribeCount(), 1);
		$this->assertAccepted($eDelivery);

		// Sans DeliveryLib : la clôture est venue après la livraison, et le produit refuse d'écrire après coup dans un
		// exercice clos
		Delivery::model()->update($eDelivery, ['date' => self::CLOSED]);

		$this->assertRefused(s("Exercice clos"), $eDelivery, self::CLOSED);

	}

	/** La fiche : rien de livré, puis une livraison faite, puis cette livraison dans l'exercice clos. */
	public function testRecordRow(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::CLOSED, \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->isClosed(), 'la structure '.static::STRUCTURE.' porte un exercice clos le '.self::CLOSED) === FALSE) {
			return;
		}

		$ePass = $this->subscribeCount();

		$read = function() use($ePass): array {

			$rows = implode('', $this->getRecordRows($this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1], 'deliveries'));

			return [str_contains($rows, 'href="/pass/delivery:correct?id='), self::readGestureRefusal($rows, s("Corriger"))];

		};

		$this->assertEquals([FALSE, NULL], $read(), 'rien de livré, rien à corriger');

		$eDelivery = $this->done($ePass, 1);

		$this->assertEquals([TRUE, NULL], $read(), 'témoin : une livraison à corriger');

		// Sans DeliveryLib : comme `testFrozen()`, la clôture est venue après la livraison
		Delivery::model()->update($eDelivery, ['date' => self::CLOSED]);

		$this->assertEquals([FALSE, s("Exercice clos")], $read(), 'dans un exercice clos');

	}

	public function testCanceled(): void {

		$ePass = $this->subscribeCount($this->getPaid(self::SUBSCRIBED));
		$eDelivery = $this->done($ePass, 1);
		$this->assertAccepted($eDelivery);

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDelivery['id']]))), 'décor : résilié après la livraison faite');

		// Sans PassLib : le marquage et la résiliation se datent de l'horloge de MySQL, la même seconde ici, et la livraison
		// marquée après la résiliation est celle qui se remet à livrer (`Delivery::acceptUndoCanceled()`)
		Delivery::model()->update($eDelivery, ['doneAt' => self::DATE.' 09:00:00']);
		Pass::model()->update($ePass, ['canceledAt' => self::DATE.' 10:00:00']);

		$this->assertRefused(s("Abonnement résilié"), $eDelivery);

	}

	// Le client a repris la même offre : une livraison se remet à livrer, sauf quand c'est la seule livraison de l'abonnement
	public function testRenewed(): void {

		$this->setClock(self::SUBSCRIBED);

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 1, 'weekday' => 4]);
		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE]);

		$this->setClock(self::DATE);

		$eDelivery = $this->done($ePass, 1);
		$this->assertAccepted($eDelivery);

		$this->subscribe($eOffer, ['startAt' => '2026-12-17']);

		$this->assertRefused(s("Abonnement renouvelé"), $eDelivery);

	}

	public function testPro(): void {

		$eCustomer = $this->createCustomer('Mathis', 'Lac');
		$ePass = $this->subscribeCount($this->getPaid(self::SUBSCRIBED), $eCustomer);

		$this->done($ePass, 1);
		$eDelivery = $this->done($ePass, 2);
		$this->assertAccepted($eDelivery);

		$response = $this->callApi('PUT', 'customer/{id}', body: [
			'properties' => ['category', 'commercialName'],
			'category' => \selling\Customer::PRO,
			'commercialName' => 'Jardins du Lac',
		], get: ['id' => $eCustomer['id']]);

		$this->assertEquals(200, $response['status'], 'décor : son abonnement terminé, le client devient professionnel');
		$this->setAdminOnline();

		$this->assertRefused(s("Client professionnel"), $eDelivery);

	}

	public function testWalletDisabled(): void {

		$eCustomer = $this->createCustomer('Ana', 'Petit');
		$ePass = $this->runOpen(fn() => $this->subscribeCount([], $eCustomer, Offer::WALLET));

		// Sans `build()`, comme `WalletFixtureTest::credit()` : le décor veut un solde exact, le prix des deux livraisons
		$this->runOpen(fn() => \payment\WalletLib::create(new \payment\Wallet([
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'source' => \payment\Wallet::IN_MANUAL,
			'amount' => 30.0,
			'description' => 'Crédit du décor',
			'createdAt' => \Clock::datetime(),
		])));

		$this->done($ePass, 1);
		$eDelivery = $this->done($ePass, 2);
		$this->assertAccepted($eDelivery);

		$this->assertEquals([TRUE, TRUE, NULL], $this->readUndoPanel($eDelivery), 'témoin : le panneau de la fiche corrige sa date et la remet à livrer');

		$fw = new \FailWatch();

		\payment\WalletLib::disable(\selling\CustomerLib::getById($eCustomer['id']));

		$this->assertTrue($fw->ok(), 'décor : les deux parts réglées, la cagnotte se désactive '.json_encode($fw->get()));

		$this->assertRefused(s("Cagnotte désactivée"), $eDelivery);
		$this->assertEquals([TRUE, FALSE, s("Cagnotte désactivée")], $this->readUndoPanel($eDelivery), 'le panneau corrige encore sa date, et dit pourquoi elle ne se remet pas à livrer');

	}

	private function assertAccepted(Delivery $eDelivery): void {
		$this->assertEquals([[TRUE, TRUE], NULL], [$this->describeUndo($eDelivery, self::DATE), $this->readUndoRefusal($eDelivery)], 'témoin : la livraison repasse à Confirmé, au glissé aussi, sans raison');
	}

	private function assertRefused(string $reason, Delivery $eDelivery, string $date = self::DATE): void {
		$this->assertEquals([FALSE, FALSE], $this->describeUndo($eDelivery, $date), 'ni menu ni glissé, '.$reason);
		$this->assertEquals($reason, $this->readUndoRefusal($eDelivery), 'la fiche dit la raison');
	}

	// Un abonnement de deux livraisons sans date fixée, l'horloge au jour des livraisons
	private function subscribeCount(array $input = [], \selling\Customer $eCustomer = new \selling\Customer(), string $paymentMode = Offer::SUBSCRIPTION): Pass {

		$this->setClock(self::SUBSCRIBED);

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2, 'paymentMode' => $paymentMode]), ['startAt' => NULL] + $input, $eCustomer);

		$this->setClock(self::DATE);

		return $ePass;

	}

	// La livraison de cette position marquée livrée, relue en base
	private function done(Pass $ePass, int $position): Delivery {

		$getDelivery = fn() => $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($getDelivery())), 'décor : la livraison '.$position.' faite');

		return $getDelivery();

	}

}
?>
