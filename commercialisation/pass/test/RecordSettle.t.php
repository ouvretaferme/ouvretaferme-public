<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Les gestes de règlement que « Plus d'actions » ouvre sur la fiche d'un abonnement, dans chaque état et pour chaque rôle,
 * et ce que leurs routes en font.
 *
 * - Chaque geste montré est accepté par sa route, pour qui le lit, et le panneau de règlement ramène à la fiche ;
 * - « Ne sera pas payé » se pose et se défait depuis la fiche, sur la vente comme sur la facture ;
 * - une carte dont le débit attend sa réponse ferme le lien de paiement, « Ne sera pas payé » et « Changer le règlement »,
 *   même quand une autre échéance est en retard ;
 * - un lien de paiement actif suspend le débit de la carte, et la rangée Carte le dit ;
 * - le lien de paiement créé depuis la fiche y ramène, et ne se lit que par qui écrit dans les ventes.
 *
 * Les autres disques sont dans `RecordGesture`, le TPE et les contestations dans `RecordSettleReader`.
 *
 * L'offre par défaut : 240 € pour vingt-quatre livraisons de 10 € à la demande, réglée en trois fois 80 €. Le prestataire des
 * liens est celui des tests (`PartnerProviderFixture`).
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=RecordSettle
 */
class RecordSettleTest extends CreditNoteFixtureTest {

	const TODAY = '2026-12-05 12:00:00';

	const NOTE = 'Noter le règlement';
	const UPDATE = 'Changer le règlement';
	const NEVER = 'Ne sera pas payé';
	const LINK = 'Créer un lien de paiement';
	const COMMENT = 'Commenter l\'abonnement';
	const CANCEL_DELIVERY = 'Annuler une livraison';
	const CANCEL = 'Résilier l\'abonnement';

	public function setUp(): void {

		parent::setUp();

		$this->openLinks();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();

		parent::tearDown();

		\payment\LinkLib::clearCache();

	}

	/**
	 * Chaque état, pour l'administrateur puis pour un membre au rôle vente : les gestes, dans leur ordre. Leurs panneaux
	 * s'ouvrent pour l'un comme pour l'autre, et « Ne sera pas payé » s'enregistre.
	 */
	public function testStates(): void {

		foreach([
			'en cours, rien de réglé' => [
				fn() => $this->subscribeThree(),
				[self::NEVER, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::NEVER, self::LINK, self::COMMENT],
			],
			'en cours, une échéance réglée' => [
				fn() => $this->subscribePaid(80.0),
				[self::UPDATE, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::UPDATE, self::LINK, self::COMMENT],
			],
			'en retard' => [
				fn() => $this->subscribeLate(),
				[self::NEVER, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::NEVER, self::LINK, self::COMMENT],
			],
			// « Noter le règlement » y porte déjà « Ne sera pas payé »
			'en une fois, rien de réglé' => [
				fn() => $this->subscribeCount(self::PRICE, self::DELIVERIES, 1),
				[self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::LINK, self::COMMENT],
			],
			'soldé' => [
				fn() => $this->subscribePaid(self::PRICE),
				[self::UPDATE, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::UPDATE, self::COMMENT],
			],
			'facturé, la facture en création' => [
				fn() => $this->subscribeInvoiced(FALSE),
				[self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::COMMENT],
			],
			// La facture se règle avec le droit de l'administrateur
			'facturé' => [
				fn() => $this->subscribeInvoiced(),
				[self::NEVER, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::COMMENT],
			],
			'réglé par la cagnotte' => [
				fn() => $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'paymentMode' => Offer::WALLET]), ['startAt' => NULL], invoiced: FALSE)),
				[self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::COMMENT],
			],
			// La fiche dit alors « Rien à régler »
			'toutes ses livraisons annulées, rien de réglé' => [
				fn() => $this->subscribeAllCanceled(),
				[self::COMMENT],
				[self::COMMENT],
			],
			// Les avoirs de ses livraisons soldent la facture, qui reste émise
			'facturé, puis toutes ses livraisons annulées, rien de réglé' => [
				fn() => $this->subscribeAllCanceled(isInvoiced: TRUE),
				[self::COMMENT],
				[self::COMMENT],
			],
			// 80 € à rendre au client, que « Noter le remboursement » propose à part
			'facturé, puis toutes ses livraisons annulées, une échéance réglée' => [
				fn() => $this->subscribeAllCanceled(isInvoiced: TRUE, paid: 80.0),
				[self::UPDATE, self::COMMENT],
				[self::COMMENT],
			],
			'facturé, une échéance réglée' => [
				function(): Pass {

					$ePass = $this->subscribeInvoiced();
					$this->payPiece($ePass);

					return $ePass;

				},
				[self::UPDATE, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::COMMENT],
			],
			// Le règlement se change alors sur la facture électronique
			'facturé, sa facture électronique envoyée' => [
				function(): Pass {

					$ePass = $this->subscribeInvoiced();
					$this->sendToPlatform($this->getPiece($this->getSale($ePass)));

					return $ePass;

				},
				[self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL],
				[self::COMMENT],
			],
			'résilié, encore livré' => [
				fn() => $this->cancelAfter($this->subscribeLate(), 5),
				[self::NEVER, self::LINK, self::COMMENT, self::CANCEL_DELIVERY],
				[self::NEVER, self::LINK, self::COMMENT],
			],
			'résilié et clos, son reste dû' => [
				fn() => $this->cancelAfter($this->subscribeLate(), 1),
				[self::NEVER, self::LINK, self::COMMENT],
				[self::NEVER, self::LINK, self::COMMENT],
			],
		] as $case => [$subscribe, $expected, $expectedSeller]) {

			$this->setClock(self::TODAY);

			$ePass = $subscribe();

			$this->runAsSeller(function() use($ePass, $expectedSeller, $case): void {

				$this->assertEquals($expectedSeller, array_keys($this->readMore($ePass)), $case.', le vendeur');
				$this->assertPanelsOpened($ePass, $case.', le vendeur');

			});

			$this->assertEquals($expected, array_keys($this->readMore($ePass)), $case.', l\'administrateur');
			$this->assertPanelsOpened($ePass, $case.', l\'administrateur');

			if(in_array(self::NEVER, $expected, TRUE)) {
				$this->markNeverPaid($ePass, $case);
			}

		}

	}

	/**
	 * « Ne sera pas payé », puis « Changer le règlement », dont la ligne est retirée avant d'enregistrer : l'abonnement
	 * revient à l'état d'avant, sur sa vente comme sur sa facture.
	 */
	public function testNeverPaidThereAndBack(): void {

		foreach([
			'sans facture' => fn() => $this->subscribeThree(),
			'facturé' => fn() => $this->subscribeInvoiced(),
		] as $case => $subscribe) {

			$ePass = $subscribe();
			$labels = array_keys($this->readMore($ePass));

			$this->assertEquals([TRUE, FALSE], [in_array(self::NEVER, $labels, TRUE), in_array(self::UPDATE, $labels, TRUE)], $case.' : témoin, l\'abonnement se marque et n\'a aucun règlement à changer');

			$this->markNeverPaid($ePass, $case);

			$this->assertEquals([self::UPDATE, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), $case.', marqué : les gestes');

			$ePiece = $this->getPiece($this->getSale($ePass));

			$this->assertEquals('/'.$this->getPiecePage($ePiece).':updatePayment?id='.$ePiece['id'].'&origin=pass', $this->readMore($ePass)[self::UPDATE]->getAttribute('href'), $case.', marqué : « Changer le règlement » ouvre le panneau de la pièce');
			$this->assertSaved($this->postPiecePanel($ePiece, $this->removeLines($this->readPanelForm($this->renderPiecePanel($ePiece)))), $case.' : sans ligne, le panneau');

			$this->assertFalse($this->getRecordData($ePass)->isNeverPaid(), $case.' : la marque est défaite');
			$this->assertEquals($labels, array_keys($this->readMore($ePass)), $case.' : les gestes d\'avant');

		}

	}

	/**
	 * « Changer le règlement » ouvert dans un onglet neuf : le panneau dit le geste et, enregistré, ramène à la fiche, que le
	 * règlement soit sur la vente ou sur la facture. Ouvert par « Noter le règlement », il dit ce geste-là, même quand un
	 * règlement est déjà noté.
	 */
	public function testUpdateReturn(): void {

		foreach([
			'sans facture' => ['Sale', fn() => $this->subscribeThree()],
			'facturé' => ['Invoice', fn() => $this->subscribeInvoiced()],
		] as $case => [$element, $subscribe]) {

			$ePass = $subscribe();
			$this->payPiece($ePass);

			$panel = $this->openPanel($this->readMore($ePass)[self::UPDATE]->getAttribute('href'));

			$this->assertEquals(self::UPDATE, $panel->title, $case.' : le titre du panneau');

			$ePiece = $this->getPiece($this->getSale($ePass));
			$note = $this->findRendered($this->renderRecord($ePass), 'a[href="/'.$this->getPiecePage($ePiece).':updatePayment?id='.$ePiece['id'].'&new=1&origin=pass"]');

			$this->assertEquals(self::NOTE, $this->openPanel($note->getAttribute('href'))->title, $case.' : le titre du panneau, ouvert par « Noter le règlement »');

			$action = $this->postPiecePanel($ePiece, $this->payFirstLine($this->readPanelForm($panel->body), 160.0));

			$this->assertEquals([\RedirectAction::class, PassUi::url($ePass).'?success=selling\\'.$element.'::updatedPayment', 'HTTP/1.1 302 Found'], $this->describeAction($action), $case.' : le retour à la fiche');
			$this->assertEquals(80.0, $this->getRecordData($ePass)->getSettledRemaining(), $case.' : 160 € réglés sur 240 €');

		}

	}

	/**
	 * Marqué sur sa vente, puis facturé : la facture ne porte pas la marque, que la fiche garde. Elle n'a aucun règlement à
	 * changer. « Noter le règlement » lève la marque, et « Changer le règlement » revient avec le règlement noté.
	 */
	public function testNeverPaidThenInvoiced(): void {

		$ePass = $this->subscribeThree();

		$this->markNeverPaid($ePass, 'sur la vente');

		self::createInvoices($ePass['sale']);
		$eInvoice = $this->getPiece($this->getSale($ePass));

		$this->assertEquals([NULL, TRUE], [$eInvoice['paymentStatus'], $this->getRecordData($ePass)->isNeverPaid()], 'témoin : la vente seule porte la marque');
		$this->assertEquals([self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'facturé, la marque ne se repose pas et rien ne se change');

		$note = $this->findRendered($this->renderRecord($ePass), 'a[href="/selling/invoice:updatePayment?id='.$eInvoice['id'].'&new=1&origin=pass"]');

		$action = $this->postPiecePanel($eInvoice, $this->payFirstLine($this->readPanelForm($this->openPanel($note->getAttribute('href'))->body), 80.0));

		$this->assertEquals([\RedirectAction::class, PassUi::url($ePass).'?success=selling\\Invoice::updatedPayment', 'HTTP/1.1 302 Found'], $this->describeAction($action), '80 € notés par « Noter le règlement »');

		$this->assertFalse($this->getRecordData($ePass)->isNeverPaid(), 'le règlement lève la marque');
		$this->assertEquals([self::UPDATE, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'le règlement noté se change');

	}

	/**
	 * Résilié après deux livraisons, la 1re échéance réglée : ses avoirs soldent la facture. Elle refuse la marque comme le
	 * lien, et la fiche n'offre ni l'un ni l'autre.
	 */
	public function testCoveredInvoice(): void {

		$eInvoice = $this->createCanceledFinal(2);
		$ePass = PassLib::getById($this->getSale(new \selling\Sale(['id' => first($eInvoice['sales'])]))['pass']['id']);

		$this->assertEquals([TRUE, 0.0], [$eInvoice->acceptNeverPaid(), $this->getRecordData($ePass)->getSettledRemaining()], 'témoin : l\'état de la facture seul laisserait marquer un abonnement qui ne doit plus rien');
		$this->assertEquals([], array_intersect([self::NEVER, self::LINK], array_keys($this->readMore($ePass))), 'la fiche');
		$this->assertEquals(\FailAction::class, $this->describeAction($this->runAddress('/selling/invoice:doUpdateNeverPaid', 'POST', ['id' => (string)$eInvoice['id']]))[0], 'la route');

	}

	/** Le débit de la 1re échéance sans réponse du prestataire. */
	public function testCardUnknown(): void {
		$this->assertCardAwaited(PassCardLib::UNKNOWN, Payment::UNKNOWN, isLate: FALSE);
	}

	/**
	 * Le débit de la 1re échéance en cours et la 2e en retard, que « Noter le règlement » réclame : un lien payé ou un
	 * abonnement marqué recevrait encore l'argent du débit.
	 */
	public function testCardProcessingThenLate(): void {
		$this->assertCardAwaited(PassCardLib::WAITING, Payment::PROCESSING, isLate: TRUE);
	}

	/**
	 * La 1re échéance réglée à la main, le débit de la 2e en cours : le règlement d'une échéance que la carte prend ne se
	 * change pas depuis la fiche.
	 */
	public function testCardAfterPayment(): void {

		$this->runWithDebits(function(): void {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);

			$this->addPayment($this->getSale($ePass), 10.0);
			$this->saveCardBefore($ePass, 2);

			$this->assertEquals([self::UPDATE, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'témoin : la veille du débit');

			$this->debitCard($ePass, PassCardLib::WAITING, Payment::PROCESSING, 2);

			$this->assertEquals([self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'le débit en cours');

		});

	}

	/**
	 * La 1re échéance réglée à la main, la 2e refusée : le client reçoit un lien de paiement. Quand un débit de la 1re est
	 * resté sans réponse du prestataire, il peut encore aboutir : aucun lien ne se crée, rien n'échoue en chemin, et l'e-mail
	 * dit auprès de qui régler. Ce débit conclu, la fiche offre le lien.
	 */
	public function testFallbackLink(): void {

		$this->runWithDebits(function(): void {

			$countLinks = fn(Pass $ePass): int => \payment\LinkLib::getByElement($this->getSale($ePass))->count();

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);

			$this->addPayment($this->getSale($ePass), 10.0);
			$this->saveCardBefore($ePass, 2);

			$this->assertEquals(['auprès de la structure' => FALSE, 'la phrase du lien' => TRUE, 'le bouton du lien' => TRUE], $this->readRefused($ePass, 2), 'témoin, sans autre débit : l\'e-mail');
			$this->assertEquals(1, $countLinks($ePass), 'témoin, sans autre débit : le lien');

			$this->setClock(self::TODAY);

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);

			$this->saveCardBefore($ePass);
			$this->debitCard($ePass, PassCardLib::UNKNOWN, Payment::UNKNOWN);
			$this->addPayment($this->getSale($ePass), 10.0);

			$this->assertEquals(['auprès de la structure' => TRUE, 'la phrase du lien' => FALSE, 'le bouton du lien' => FALSE], $this->readRefused($ePass, 2), 'un débit sans réponse : l\'e-mail');
			$this->assertEquals(0, $countLinks($ePass), 'un débit sans réponse : aucun lien');
			$this->assertEquals([], array_values(array_filter($this->warnings, fn(string $warning) => str_contains($warning, 'Payment link'))), 'aucun échec de lien');
			$this->assertEquals([self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'un débit sans réponse : la fiche');

			// La reprise de la nuit suivante, l'issue lue chez le prestataire
			$this->setClock(self::addDays(\Clock::date(), 1).' 04:25:00');
			$this->runOpen(fn() => PaymentLib::resumeCards(Payment::UNKNOWN));

			$this->assertDecorPresent(PaymentLib::getByPass($ePass)[1]['card'] === Payment::FAILED, 'le débit de la 1re échéance conclu');
			$this->assertEquals([self::UPDATE, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'ce débit conclu : la fiche');

		});

	}

	/**
	 * Un lien de paiement actif suspend le débit de la carte, et la rangée Carte le dit. Le lien supprimé depuis la fiche, elle
	 * redonne la date du débit.
	 */
	public function testCardSuspended(): void {

		$this->runWithDebits(function(): void {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);

			$this->saveCardBefore($ePass);

			$readCard = fn(): string => self::readRendered($this->findRendered($this->getRecordItems($this->renderRecord($ePass))['Carte'], '.util-annotation')->innerHTML);
			$next = 'Prochain débit le '.self::readRendered(PassUi::getDate(PaymentLib::getByPass($ePass)[1]['dueAt']));

			$this->assertEquals($next, $readCard(), 'témoin : sans lien');

			$this->createLink($ePass['sale'], 10.0);

			$this->assertEquals('Débit suspendu, un lien de paiement est actif', $readCard(), 'le lien actif');

			$this->assertSaved($this->clickRendered($this->findRendered($this->renderRecord($ePass), 'a[data-ajax="/payment/link:doDelete"]')), '« Supprimer » le lien');

			$this->assertEquals($next, $readCard(), 'le lien supprimé');

		});

	}

	/**
	 * Le panneau du lien ouvert depuis la fiche garde d'où il vient, et la création y ramène, que la pièce soit la vente ou la
	 * facture. Sans cette origine, ou quand la pièce n'a pas de fiche à ouvrir, elle mène à la page de la pièce.
	 */
	public function testLinkReturn(): void {

		$create = function(string $source, \Element $ePiece, ?string $origin): string {

			$action = $this->runPage('payment/link', 'doCreate', 'POST', [
				'structure' => (string)$this->eStructure['id'],
				'source' => $source,
				$source => (string)$ePiece['id'],
				'partner' => \payment\Link::STRIPE,
				'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
				'amountIncludingVat' => '80',
			] + (($origin === NULL) ? [] : ['origin' => $origin]));

			return implode(' ', array_slice($this->describeAction($action), 1));

		};

		$created = '?success=payment\\Link::created';

		foreach([
			'la vente' => ['sale', '/vente/', fn() => $this->subscribeThree()],
			'la facture' => ['invoice', '/facture/', fn() => $this->subscribeInvoiced()],
		] as $case => [$source, $page, $subscribe]) {

			$ePass = $subscribe();
			$ePiece = $this->getPiece($this->getSale($ePass));

			$href = $this->readMore($ePass)[self::LINK]->getAttribute('href');
			$origin = $this->findRendered($this->openPanel($href)->body, 'form input[name="origin"]')->getAttribute('value');

			$this->assertEquals('/payment/link:create?'.$source.'='.$ePiece['id'].'&origin=pass', $href, $case.' : l\'adresse du geste');

			$this->assertEquals(PassUi::url($ePass).$created.' HTTP/1.1 302 Found', $this->runOpen(fn() => $create($source, $ePiece, $origin)), $case.' : le retour à la fiche');
			$this->assertTrue(str_starts_with($this->runOpen(fn() => $create($source, $ePiece, NULL)), $page.$ePiece['id'].$created), $case.', sans origine : la page de la pièce');
			$this->assertTrue(str_starts_with($this->runOpen(fn() => $create($source, $ePiece, 'https://example.org')), $page.$ePiece['id'].$created), $case.', une autre origine : la page de la pièce');
			$this->assertTrue(str_starts_with($create($source, $ePiece, $origin), $page.$ePiece['id'].$created), $case.', les abonnements fermés : la page de la pièce');

		}

		$eSale = $this->createOrdinarySale();
		$this->createItem($eSale, unitPrice: 80.0);

		$this->assertTrue(str_starts_with($this->runOpen(fn() => $create('sale', $this->getSale($eSale), 'pass')), '/vente/'.$eSale['id'].$created), 'une vente ordinaire : sa page');

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'aucun appel au prestataire');

	}

	/**
	 * Le lien actif se lit sur la fiche, avec l'adresse que le client paie, et jamais par qui n'écrit pas dans les ventes. Sa
	 * carte y tient toute la colonne, quand la page d'une vente ordinaire en range deux de front.
	 */
	public function testLinkList(): void {

		$ePass = $this->subscribeThree();

		$countLinks = fn(): int => self::parseRendered($this->renderRecord($ePass))->querySelectorAll('.payment-link-url')->length;

		$this->assertEquals(0, $countLinks(), 'témoin : aucun lien');

		$this->createLink($ePass['sale'], 80.0);

		$this->assertEquals(1, $countLinks(), 'l\'administrateur');
		$this->runAsSeller(fn() => $this->assertEquals(1, $countLinks(), 'le vendeur'));

		$countColumns = function(string $html): int {

			$list = $this->findRendered($html, '.util-cards:has(.payment-link-url)')->classList;

			return $list->contains('util-cards-1') ? 1 : ($list->contains('util-cards-2') ? 2 : 0);

		};

		$eSale = $this->createOrdinarySale();
		$this->createItem($eSale, unitPrice: 80.0);
		$this->createLink($eSale, 80.0);

		$this->assertEquals([1, 2], [$countColumns($this->renderRecord($ePass)), $countColumns($this->renderSalePlain($eSale))], 'une colonne sur la fiche, deux sur la page d\'une vente ordinaire');

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(fn() => $this->assertEquals([0, []], [$countLinks(), $this->readMore($ePass)], 'qui lit sans écrire n\'a ni lien ni geste'));

	}

	// Un lien de paiement sur la vente, tel que son panneau le poste
	private function createLink(\selling\Sale $eSale, float $amount): void {

		$action = $this->runOpen(fn() => $this->runPage('payment/link', 'doCreate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'source' => 'sale',
			'sale' => (string)$eSale['id'],
			'partner' => \payment\Link::STRIPE,
			'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
			'amountIncludingVat' => (string)$amount,
		]));

		$this->assertEquals(\RedirectAction::class, $this->describeAction($action)[0], 'décor : le lien est créé');

	}

	/**
	 * Comment régler, d'après l'e-mail que le client reçoit du débit refusé de l'échéance `$position`.
	 *
	 * @return array<string, bool>
	 */
	private function readRefused(Pass $ePass, int $position): array {

		$email = $ePass['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, fn() => $this->debitCard($ePass, PassCardLib::FAILED, Payment::FAILED, $position));

		$cEmail = \mail\Email::model()
			->select(['id', 'html'])
			->whereId('>', $eEmailLast->empty() ? 0 : $eEmailLast['id'])
			->whereTo($email)
			->getCollection();

		$this->assertDecorPresent($cEmail->count() === 1, 'l\'e-mail du débit refusé');

		$html = html_entity_decode($cEmail->first()['html'], ENT_QUOTES);

		return [
			'auprès de la structure' => str_contains($html, 'directement auprès de'),
			'la phrase du lien' => str_contains($html, 'Le lien ci-dessous'),
			'le bouton du lien' => str_contains($html, 'Régler l\'échéance'),
		];

	}

	// La veille du débit, le lien et la marque ; le débit parti, ni l'un ni l'autre
	private function assertCardAwaited(string $outcome, string $card, bool $isLate): void {

		$this->runWithDebits(function() use($outcome, $card, $isLate): void {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], invoiced: FALSE);

			$this->saveCardBefore($ePass);

			$this->assertEquals([self::NEVER, self::LINK, self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'témoin : la veille du débit');

			$this->debitCard($ePass, $outcome, $card);

			if($isLate) {

				$this->letLate($ePass, 2);
				$this->assertEquals(1, substr_count($this->renderRecord($ePass), '/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass'), 'témoin : la 2e échéance se règle');

			}

			$this->assertEquals([self::COMMENT, self::CANCEL_DELIVERY, self::CANCEL], array_keys($this->readMore($ePass)), 'le débit attend sa réponse');

		});

	}

	// Une carte débitée par le prestataire des tests, avec des liens de paiement
	private function runWithDebits(\Closure $run): void {

		$this->runWithCards(function() use($run): void {

			$this->openLinks();
			$this->setClock(self::TODAY);

			$run();

		});

	}

	// Les liens de paiement du prestataire des tests, sur la structure du décor
	private function openLinks(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);
		\payment\PartnerLib::clearCache();
		\payment\LinkLib::clearCache();

	}

	private function subscribePaid(float $amount): Pass {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), $amount);

		return $ePass;

	}

	private function subscribeInvoiced(bool $generated = TRUE): Pass {

		$ePass = $this->subscribeThree();
		self::createInvoices($ePass['sale']);

		if($generated) {
			$this->getPiece($this->getSale($ePass));
		}

		return $ePass;

	}

	// 240 € en trois fois, facturé ou non, rien ou la 1re échéance réglée, puis les six livraisons annulées une à une
	private function subscribeAllCanceled(bool $isInvoiced = FALSE, float $paid = 0.0): Pass {

		$ePass = $this->subscribeCount(self::PRICE, 6, 3);

		if($isInvoiced) {
			self::createInvoices($ePass['sale']);
			$this->getPiece($this->getSale($ePass));
		}

		if($paid > 0.0) {
			$this->payPiece($ePass);
		}

		foreach($this->getDeliveries($ePass) as $eDelivery) {
			$this->assertTrue($this->cancelDelivery($ePass, $eDelivery['position']), 'décor : la livraison '.$eDelivery['position'].' annulée');
		}

		$this->assertDecorPresent($this->readRecord($ePass) === [0.0, 0.0, $paid], 'un abonnement qui ne doit rien, '.$paid.' € à rendre au client');

		return $ePass;

	}

	// Trois échéances de 10 €, rien de réglé, la 1re livraison faite et la 1re échéance passée d'un jour
	private function subscribeLate(): Pass {

		$ePass = $this->subscribe($this->createOffer(['frequency' => Offer::W2]), ['payments' => 3], invoiced: FALSE);
		$date = $this->getDeliveries($ePass)->first()['date'];

		$this->setClock($date.' 12:00:00');
		$this->done($ePass, 1);
		$this->setClock(self::addDays($date, 1).' 12:00:00');

		return $ePass;

	}

	private function cancelAfter(Pass $ePass, int $position): Pass {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['position'] === $position)->first()['id']
		])), 'décor : résilié après la livraison '.$position);

		return $ePass;

	}

	private function markNeverPaid(Pass $ePass, string $case): void {

		$this->assertSaved($this->clickRendered($this->readMore($ePass)[self::NEVER]), $case.' : « Ne sera pas payé »');
		$this->assertTrue($this->getRecordData($ePass)->isNeverPaid(), $case.' : l\'abonnement est marqué');

	}

	// Un panneau que chaque lien de « Plus d'actions » ouvre
	private function assertPanelsOpened(Pass $ePass, string $case): void {

		foreach($this->readMore($ePass) as $label => $link) {

			if($link->hasAttribute('href')) {
				$this->assertTrue($this->openAddress($link->getAttribute('href')) instanceof \ViewAction, $case.' : « '.$label.' » s\'ouvre');
			}

		}

	}

	private function openAddress(string $href): \Action {

		$url = parse_url($href);
		parse_str($url['query'], $input);

		return $this->runAddress($url['path'], 'GET', $input);

	}

	// Le même panneau, chargé en page
	private function openPanel(string $href): \Panel {

		$url = parse_url($href);
		parse_str($url['query'], $input);

		[$page, $action] = explode(':', ltrim($url['path'], '/'));

		return $this->buildPanel($page, $action, $input);

	}

	// Toutes les lignes retirées du panneau : il n'envoie plus que sa ligne modèle, la dernière
	private function removeLines(array $input): array {

		foreach(self::FIELDS as $property) {
			$input[$property] = [array_last($input[$property])];
		}

		return $input;

	}

	/**
	 * Les gestes que « Plus d'actions » ouvre, dans leur ordre, par leur libellé.
	 *
	 * @return array<string, \Dom\Element>
	 */
	private function readMore(Pass $ePass): array {

		$links = [];

		foreach(self::parseRendered($this->renderRecord($ePass))->querySelectorAll('.util-record-actions .dropdown-list a:not(.disabled)') as $link) {
			$links[self::readRendered($link->innerHTML)] = $link;
		}

		return $links;

	}

}
?>
