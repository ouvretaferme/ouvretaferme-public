<?php
namespace pass;

/**
 * L'adresse de la vente d'un abonnement (`/vente/<id>`), que les listes, la banque, la caisse et les e-mails déjà envoyés
 * ouvrent : elle mène à la fiche de l'abonnement, où la souscription se lit et se règle.
 *
 * - Elle y mène dans tous les états, pour tous ceux qui lisent les ventes, en 302 et à la place de l'adresse dans
 *   l'historique du navigateur, sans quoi « Retour » y retomberait ;
 * - la fiche ne lie pas cette adresse, et le panneau « Facturer » la lie sous le nom d'un abonnement ;
 * - une livraison, un avoir, une souscription au panier et une vente ordinaire gardent leur page ;
 * - la souscription la garde aussi quand la structure n'a plus les abonnements, dont la fiche n'existe plus ;
 * - facturée, elle ne donne au vendeur aucun geste sur sa facture ;
 * - un membre au seul rôle comptabilité y reçoit un refus.
 *
 * Ce qu'une vente ordinaire garde de sa page et de ses requêtes est dans `SaleWithoutSubscription`.
 *
 * L'offre par défaut : 240 € pour vingt-quatre livraisons de 10 € à la demande, réglée en trois fois 80 €.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=SaleRedirect
 */
class SaleRedirectTest extends CreditNoteFixtureTest {

	/** L'administrateur, le vendeur, puis le compte qui lit une structure école sans en être membre. */
	public function testReaders(): void {

		$ePass = $this->subscribeThree();

		// En ligne de commande, les arguments de la requête sont ceux du lancement
		$this->assertTrue(LIME_REQUEST_ARGS !== '', 'témoin : la requête a des arguments');

		$this->assertRedirected($ePass, 'l\'administrateur');
		$this->runAsSeller(fn() => $this->assertRedirected($ePass, 'le vendeur'));

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(function() use($ePass) {

			$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

			$this->assertEquals([TRUE, FALSE], [$eStructure->canSelling(), $eStructure->canWriteSelling()], 'témoin : le compte lit les ventes sans y écrire');
			$this->assertRedirected($ePass, 'qui lit sans écrire');

		});

	}

	/** Dans chaque état, l'adresse mène à la fiche, et la fiche ne lie que les ventes des livraisons et les avoirs. */
	public function testStates(): void {

		foreach($this->getStates() as $case => $subscribe) {

			$ePass = $subscribe();

			$this->assertRedirected($ePass, $case);

			$sales = $this->getDeliveries($ePass)
				->find(fn(Delivery $eDelivery) => $eDelivery['sale']->notEmpty())
				->makeArray(fn(Delivery $eDelivery) => $eDelivery['sale']['id']);

			$this->assertEquals(self::sortIds([...$sales, ...$this->getCreditNotes($ePass)->getIds()]), $this->readSaleLinks($ePass), $case.' : les ventes que la fiche lie');

		}

	}

	/** Une structure qui a les abonnements : ses autres ventes s'ouvrent sur leur page. */
	public function testOtherSales(): void {

		$this->setContracts();

		[$ePass, $eSaleCredit] = $this->createRefundable(invoiced: FALSE);
		$eSaleBasket = $this->createBasket();

		$this->assertEquals([TRUE, FALSE], [$eSaleCredit['pass']->is($ePass), $eSaleCredit->isPassSubscription()], 'témoin : l\'avoir porte l\'abonnement');
		$this->assertEquals([\selling\Sale::BASKET, TRUE], [$eSaleBasket['preparationStatus'], $eSaleBasket['pass']->empty()], 'témoin : au panier, l\'abonnement n\'existe pas encore');

		foreach([
			'une livraison' => $this->getDeliveries($ePass)->first()['sale'],
			'un avoir' => $eSaleCredit,
			'une souscription au panier' => $eSaleBasket,
			'une vente ordinaire' => $this->createOrdinarySale(),
		] as $case => $eSale) {
			$this->assertEquals([\ViewAction::class], $this->describeAction($this->runOpen(fn() => $this->openSale($eSale))), $case.' garde sa page');
		}

	}

	/** Les abonnements fermés à la structure, une échéance réglée : la page de la vente reste, avec son geste. */
	public function testClosed(): void {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), 80.0);

		$this->assertRedirected($ePass, 'témoin, les abonnements ouverts');
		$this->assertFalse(PassSetting::isActive($this->eStructure), 'témoin : hors de `runOpen()`, les abonnements sont fermés à la structure');
		$this->assertEquals([\NotExistsAction::class], $this->describeAction($this->runPage('pass/pass', '/abonnement/{id}', 'GET', ['id' => (string)$ePass['id']])), 'témoin : la fiche n\'existe pas');

		$update = $this->findRendered($this->renderClosed($ePass['sale']), '#sale-update-'.$ePass['sale']['id'].' a[href="/selling/sale:updatePayment?id='.$ePass['sale']['id'].'"]');

		$this->assertEquals('Changer le règlement', self::readRendered($update->innerHTML), 'son menu');

	}

	/** Le panneau qui crée la facture nomme la pièce qu'il facture, devant le lien qui y mène. */
	public function testInvoicePanel(): void {

		[$ePass, $eSaleCredit] = $this->createRefundable(invoiced: FALSE);

		$this->assertEquals('Abonnement', $this->readInvoicePanel($this->getSale($ePass)), 'un abonnement');

		// Un avoir de livraisons ne se facture qu'une fois l'abonnement facturé
		$this->assertInvoiced($ePass['sale'], 'décor : la facture de l\'abonnement');

		$this->assertEquals('Vente', $this->readInvoicePanel($eSaleCredit), 'l\'avoir de ses livraisons');
		$this->assertEquals('Vente', $this->readInvoicePanel($this->createOrdinarySale()), 'une vente ordinaire');

	}

	/**
	 * Un abonnement facturé, sa facture réglée ou non : le vendeur y lit la facture, que l'administrateur seul modifie, et n'a
	 * aucun geste sur elle, ni sur la fiche ni sur la page de la vente d'une structure aux abonnements fermés.
	 */
	public function testSellerInvoiced(): void {

		foreach(['rien de réglé' => FALSE, 'une échéance réglée' => TRUE] as $case => $isPaid) {

			$ePass = $this->subscribeThree();
			self::createInvoices($ePass['sale']);

			$eInvoice = $this->getPiece($this->getSale($ePass));

			if($isPaid) {
				$this->payPiece($ePass);
			}

			$screens = [
				'la fiche' => fn(): string => $this->renderRecord($ePass),
				'la page de la vente, les abonnements fermés' => fn(): string => $this->renderClosed($ePass['sale']),
			];

			foreach($screens as $screen => $render) {
				$this->assertTrue($this->readInvoiceGestures($render()) !== [], $case.', '.$screen.' : témoin, l\'administrateur a un geste');
			}

			$this->runAsSeller(function() use($screens, $eInvoice, $case): void {

				foreach($screens as $screen => $render) {

					$html = $render();

					$this->assertTrue(str_contains($html, 'href="/facture/'.$eInvoice['id'].'"'), $case.', '.$screen.' : le vendeur ouvre la facture');
					$this->assertEquals([], $this->readInvoiceGestures($html), $case.', '.$screen.' : aucun geste');

				}

			});

		}

	}

	/**
	 * Venu du cahier de caisse ou du rapprochement, un membre qui tient la comptabilité sans lire les ventes : le même refus,
	 * les abonnements ouverts ou fermés, dans une page comme dans un panneau. La fiche le refuse aussi.
	 */
	public function testAccountantRefused(): void {

		$ePass = $this->subscribeThree();

		$eRole = \structure\Role::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereAdmin(FALSE)
			->whereSelling(FALSE)
			->whereAccounting(\structure\Role::FULL)
			->get();

		$this->assertTrue($eRole->notEmpty(), 'décor : la structure a un rôle comptabilité');

		$this->runAsRole($eRole, function() use($ePass): void {

			$this->assertEquals([TRUE, FALSE], [$this->eStructure->isRole('accounting', \structure\Role::FULL), $this->eStructure->canSelling()], 'témoin : la comptabilité, sans les ventes');

			$input = ['id' => (string)$ePass['sale']['id']];

			$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->openSale($ePass['sale'])), 'les abonnements fermés');

			foreach(['http', 'ajax'] as $requestedWith) {
				$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->runPageAs($requestedWith, 'selling/sale', '/vente/{id}', 'GET', $input)), 'les abonnements ouverts, en '.$requestedWith);
			}

			$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->runOpen(fn() => $this->runPage('pass/pass', '/abonnement/{id}', 'GET', ['id' => (string)$ePass['id']]))), 'la fiche');

		});

	}

	/** @return array<string, \Closure> Un abonnement neuf dans chaque état */
	private function getStates(): array {

		return [
			'en cours' => fn(): Pass => $this->subscribeThree(),
			'facturé' => function(): Pass {

				$ePass = $this->subscribeThree();
				self::createInvoices($ePass['sale']);

				return $ePass;

			},
			'réglé' => function(): Pass {

				$ePass = $this->subscribeThree();
				$this->addPayment($this->getSale($ePass), self::PRICE);

				return $ePass;

			},
			'résilié après trois livraisons' => function(): Pass {

				$ePass = $this->subscribeThree();
				$this->done($ePass, 3);
				$this->assertCanceled($ePass, 0.0, 'décor');

				return $ePass;

			},
			'résilié avant toute livraison, sa vente annulée' => function(): Pass {

				$ePass = $this->subscribeThree();
				$this->assertCanceled($ePass, 0.0, 'décor');

				return $ePass;

			},
			'« Ne sera pas payé »' => function(): Pass {

				$ePass = $this->subscribeThree();
				\payment\PaymentTransactionLib::updateNeverPaid($this->getSale($ePass));

				return $ePass;

			},
		];

	}

	private function assertRedirected(Pass $ePass, string $case): void {

		$action = $this->runOpen(fn() => $this->openSale($ePass['sale']));
		$mode = ($action instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'mode')->getValue($action) : NULL;

		$this->assertEquals(
			[\RedirectAction::class, PassUi::url($ePass).LIME_REQUEST_ARGS, 'HTTP/1.1 302 Found', 'replace'],
			[...$this->describeAction($action), $mode],
			$case.' : la fiche, avec les arguments de la requête, en 302 et sans garder l\'adresse dans l\'historique'
		);

	}

	// L'adresse de la vente, sur la structure telle que l'appelant l'a laissée, ouverte ou fermée aux abonnements
	private function openSale(\selling\Sale $eSale): \Action {
		return $this->runPage('selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSale['id']]);
	}

	// La page de la vente, les abonnements fermés : son titre et son menu, que la vue pose hors du corps, puis son corps
	private function renderClosed(\selling\Sale $eSale): string {

		[, $body, $template] = $this->renderAction($this->openSale($eSale), 'selling/sale', 'salePlain');

		return $template->mainTitle.$body;

	}

	/** @return list<int> Les ventes que la fiche lie, son titre compris */
	private function readSaleLinks(Pass $ePass): array {

		[, $body, $template] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		preg_match_all('/\/vente\/(\d+)/', $template->mainTitle.$body, $matches);

		return self::sortIds(array_map(intval(...), $matches[1]));

	}

	private static function sortIds(array $ids): array {

		$ids = array_unique($ids);
		sort($ids);

		return $ids;

	}

	// Le libellé du lien vers la vente, dans le panneau qui la facture
	private function readInvoicePanel(\selling\Sale $eSale): string {

		$html = $this->renderPanel('selling/invoice', 'create', ['customer' => (string)$eSale['customer']['id'], 'sale' => (string)$eSale['id']]);

		return self::readRendered($this->findRendered($html, '.form-group:has(a[href="'.\selling\SaleUi::url($eSale).'"]) label')->innerHTML);

	}

	/** @return list<string> Les adresses qui écrivent ou règlent une facture : ses gestes, son lien de paiement et le TPE */
	private function readInvoiceGestures(string $html): array {

		preg_match_all('/(?:href|data-ajax)="(\/(?:selling\/invoice|invoicing\/invoicing|payment\/link|sumup\/readerCheckout):[^"]*)"/', $html, $matches);

		return $matches[1];

	}

	// La souscription en ligne de l'offre par la boutique du décor, au panier du client
	private function createBasket(): \selling\Sale {

		$eOffer = $this->loadOffer($this->createOffer());

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
			'customer' => $this->getCustomer(),
		]);

		$fw = new \FailWatch();

		$ePass->build(['startAt'], ['startAt' => OfferLib::getStarts($eOffer)[0]], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Souscription refusée : '.json_encode($fw->get())));

		$eSale = PassLib::createBasket($ePass, $this->getShop(), new \shop\Point(), $this->getUser());

		return \selling\SaleLib::getById($eSale['id']);

	}

}
?>
