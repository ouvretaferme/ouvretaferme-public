<?php
namespace pass;

/**
 * La reprise des abonnements réglés en une fois souscrits avant d'avoir une échéance
 * (`commercialisation/pass/migration/2026-12-24-abonnement-echeance-unique.php`) :
 *
 * - une échéance au prix, à la première livraison non annulée, pour un abonnement qui doit, qui est réglé, qui ne sera pas
 *   payé, ou qui est résilié et réglé ou encore dû ; rejouée, la reprise ne change rien ;
 * - rien pour un abonnement résilié qui ne doit rien et n'a rien réglé, sans livraison datée, à la cagnotte ou gratuit, ni
 *   pour un abonnement en plusieurs fois, ni hors des structures où les abonnements sont ouverts ;
 * - la passe du matin n'écrit qu'à celui dont la première livraison est du jour.
 *
 * L'état d'avant s'obtient en retirant l'échéance que la souscription écrit : le produit ne le fabrique plus. Le script
 * n'écrit que des lignes, sur la connexion des modèles : la transaction de la méthode les défait.
 *
 * Lancement : dev/test package=pass file=PaymentOnceUpgrade
 */
class PaymentOnceUpgradeTest extends PassFixtureTest {

	const SCRIPT = __DIR__.'/../migration/2026-12-24-abonnement-echeance-unique.php';

	const SUBSCRIBED = '2026-11-29';
	const TODAY = '2026-12-10';

	const RHYTHM = [
		'name' => 'Panier du jeudi',
		'type' => Offer::DATES,
		'deliveries' => 6,
		'frequency' => Offer::W1,
		'weekday' => 4,
		'dates' => NULL,
		'price' => 30.0,
	];

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 6,
		'price' => 30.0,
	];

	/** Chaque abonnement repris a une échéance, au prix, à la date attendue, et sa fiche dit ce qu'il doit depuis. */
	public function testUpgraded(): void {

		$this->setClock(self::SUBSCRIBED);

		$paid = $this->getPaid(self::SUBSCRIBED);

		// Le client, la date attendue, puis le reste dû et sa part en retard le 10 décembre
		$cases = [
			'première livraison passée' => [$this->subscribeRhythm('2026-12-03'), '2026-12-03', 30.0, 30.0],
			'première livraison du jour' => [$this->subscribeRhythm(self::TODAY), self::TODAY, 30.0, 0.0],
			'première livraison à venir' => [$this->subscribeRhythm('2026-12-17'), '2026-12-17', 0.0, 0.0],
			'réglé' => [$this->subscribeRhythm('2026-12-03', $paid), '2026-12-03', 0.0, 0.0],
			'ne sera pas payé' => [$this->subscribeRhythm('2026-12-03'), '2026-12-03', 0.0, 0.0],
			'première livraison annulée' => [$this->subscribeRhythm('2026-12-03', $paid), self::TODAY, 0.0, 0.0],
			'résilié et réglé, aucune livraison gardée' => [$this->subscribeRhythm('2026-12-03', $paid), '2026-12-03', 0.0, 0.0],
			'résilié, une livraison faite à régler' => [$this->subscribeRhythm('2026-12-03'), '2026-12-03', 5.0, 5.0],
			'à la demande, une livraison faite' => [$this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL]), '2026-12-03', 30.0, 30.0],
		];

		$passes = array_map(fn(array $case) => $case[0], $cases);

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($passes['ne sera pas payé']['sale']['id']));

		$this->assertTrue(DeliveryLib::cancel($this->getDeliveries($passes['première livraison annulée'])->first()), 'décor : la première annulée');
		$this->assertTrue($this->cancelAfter($passes['résilié et réglé, aucune livraison gardée'], NULL), 'décor : résilié sans livraison');

		$this->setClock('2026-12-03');

		foreach(['résilié, une livraison faite à régler', 'à la demande, une livraison faite'] as $case) {
			$this->assertTrue(DeliveryLib::done($this->getDeliveries($passes[$case])->first()), 'décor : '.$case);
		}

		// La résiliation du code d'avant facturait toujours, et c'est cette facture que le script lit
		self::createInvoices($passes['résilié, une livraison faite à régler']['sale']);
		$this->assertTrue($this->cancelAfter($passes['résilié, une livraison faite à régler'], $this->getDeliveries($passes['résilié, une livraison faite à régler'])->first()), 'décor : résilié après la première');

		$this->setClock(self::TODAY);

		foreach($passes as $ePass) {
			$this->removePayments($ePass);
		}

		$script = require self::SCRIPT;

		$this->assertFalse($this->runOpen(fn() => $script->check()), 'des échéances manquent');

		$this->runOpen(fn() => $script->run());

		$this->assertTrue($this->runOpen(fn() => $script->check()), 'aucune ne manque plus');

		$read = fn(Pass $ePass) => PaymentLib::getByPass($ePass)->makeArray(fn(Payment $e) => [$e['id'], $e['structure']['id'], $e['position'], $e['dueAt'], $e['amount']]);
		$written = array_map($read, $passes);

		foreach($cases as $case => [$ePass, $dueAt, $owed, $owedLate]) {

			$this->assertEquals([[$this->eStructure['id'], 1, $dueAt, 30.0]], array_map(fn(array $payment) => array_slice($payment, 1), array_values($written[$case])), $case.' : une échéance');

			$ePassRecord = $this->getRecordData($ePass);

			$this->assertEquals([$owed, $owedLate], [$ePassRecord['owed'], $ePassRecord['owedLate']], $case.' : le reste dû et le retard');

		}

		$this->runOpen(fn() => $script->run());

		$this->assertEquals($written, array_map($read, $passes), 'rejouée, la reprise ne change rien');

	}

	/** Chacun posé seul à son tour : la sélection du script ne prend aucun de ces abonnements. */
	public function testLeftOut(): void {

		$this->setClock(self::SUBSCRIBED);

		$script = require self::SCRIPT;

		$create = [
			'résilié sans rien de réglé ni de dû' => function(): Pass {

				$ePass = $this->subscribeRhythm(self::TODAY);
				$this->assertTrue($this->cancelAfter($ePass, NULL), 'décor : résilié');

				return $ePass;

			},
			'résilié après la première, puis cette livraison annulée' => function(): Pass {

				$ePass = $this->subscribeRhythm(self::TODAY);

				// Facturé, comme la résiliation du code d'avant le laissait
				$this->setClock(self::TODAY);
				$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : la première faite');
				self::createInvoices($ePass['sale']);
				$this->assertTrue(DeliveryLib::undo($this->getDeliveries($ePass)->first()), 'décor : la première remise à livrer');

				$this->assertTrue($this->cancelAfter($ePass, $this->getDeliveries($ePass)->first()), 'décor : résilié après la première');
				$this->assertTrue(DeliveryLib::cancel($this->getDeliveries($ePass)->first()), 'décor : la première annulée');
				$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], 'décor : plus rien à livrer');

				$this->setClock(self::SUBSCRIBED);

				return $ePass;

			},
			'à la demande, aucune livraison faite' => fn() => $this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL]),
			'à la cagnotte, une livraison faite' => function(): Pass {

				$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['name' => 'Carnet à la cagnotte', 'paymentMode' => Offer::WALLET] + self::COUNT), ['startAt' => NULL]));
				$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), 'décor : une livraison faite');

				return $ePass;

			},
			'gratuit' => function(): Pass {

				$ePass = $this->subscribeRhythm(self::TODAY);

				// Écrit sans `build()`, qui refuse un prix nul
				Pass::model()->update($ePass, ['price' => 0.0]);

				return $ePass;

			},
			'en trois fois' => fn() => $this->subscribeRhythm(self::TODAY, ['payments' => 3]),
		];

		foreach($create as $case => $subscribe) {

			$ePass = $subscribe();
			$this->removePayments($ePass);

			$this->assertTrue($this->runOpen(fn() => $script->check()), $case.' : rien à reprendre');

			$this->runOpen(fn() => $script->run());

			$this->assertEquals([], $this->readPaymentsWritten($ePass), $case.' : aucune échéance');

		}

		$this->removePayments($this->subscribeRhythm(self::TODAY));

		$this->assertFalse($this->runOpen(fn() => $script->check()), 'témoin : un abonnement en cours se reprend');

	}

	// Une structure où les abonnements ne sont pas ouverts n'est pas touchée, ni aucune quand la liste est vide
	public function testOtherStructure(): void {

		$this->setClock(self::SUBSCRIBED);

		$ePass = $this->subscribeRhythm(self::TODAY);
		$this->removePayments($ePass);

		$script = require self::SCRIPT;
		$structures = PassSetting::$structures;

		try {

			foreach(['une autre structure' => [\structure\FixtureLib::F2], 'aucune structure' => []] as $case => $opened) {

				PassSetting::$structures = $opened;

				$this->assertTrue($script->check(), $case.' : rien à reprendre');
				$script->run();
				$this->assertEquals([], $this->readPaymentsWritten($ePass), $case.' : aucune échéance');

			}

		} finally {
			PassSetting::$structures = $structures;
		}

		$this->assertFalse($this->runOpen(fn() => $script->check()), 'témoin : la structure ouverte, il se reprend');

	}

	// Sans liste, comme en production, chaque structure est reprise. Une première passe comble ce qui manque ailleurs dans la
	// base, que la transaction défait : la seconde n'a plus que l'échéance du décor à écrire
	public function testEverywhere(): void {

		$this->setClock(self::SUBSCRIBED);

		$ePass = $this->subscribeRhythm(self::TODAY);

		$script = require self::SCRIPT;
		$structures = PassSetting::$structures;
		PassSetting::$structures = NULL;

		try {

			$script->run();
			$this->assertTrue($script->check(), 'décor : aucune échéance ne manque dans la base');

			$this->removePayments($ePass);

			$this->assertFalse($script->check(), 'il manque celle du décor');

			$script->run();

			$this->assertEquals([30.0], $this->readPaymentsWritten($ePass), 'elle est écrite');
			$this->assertTrue($script->check(), 'plus rien ne manque');

		} finally {
			PassSetting::$structures = $structures;
		}

	}

	// La reprise faite, la passe du matin n'écrit pas à ceux dont la première livraison est passée
	public function testEmailAfterUpgrade(): void {

		$this->setClock(self::SUBSCRIBED);

		$passes = array_map(fn(string $startAt) => $this->subscribeRhythm($startAt), ['2026-12-03', self::TODAY, '2026-12-17']);

		foreach($passes as $ePass) {
			$this->removePayments($ePass);
		}

		$this->setClock(self::TODAY.' 08:00:00');

		$script = require self::SCRIPT;
		$this->runOpen(fn() => $script->run());

		$this->assertEquals(1, $this->runOpen(fn() => PaymentLib::emailDue()), 'un seul e-mail');
		$this->assertEquals([FALSE, TRUE, FALSE], array_map(fn(Pass $ePass) => PaymentLib::getByPass($ePass)->first()['emailedAt'] !== NULL, $passes), 'celui du jour');

	}

	private function subscribeRhythm(string $startAt, array $input = []): Pass {
		return $this->subscribe($this->createOffer(self::RHYTHM), ['startAt' => $startAt] + $input);
	}

	// Résilié en gardant ses livraisons jusqu'à `$eDelivery`, aucune quand elle est NULL
	private function cancelAfter(Pass $ePass, ?Delivery $eDelivery): bool {
		return PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDelivery['id'] ?? 0]));
	}

	// Sans Lib : l'état d'avant la reprise, qu'aucun geste ne produit plus
	private function removePayments(Pass $ePass): void {
		Payment::model()->wherePass($ePass)->delete();
	}

}
?>
