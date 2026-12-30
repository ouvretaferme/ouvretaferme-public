<?php
namespace amap;

/**
 * La distribution et sa date de boutique : une commande que le client passe lui-même sur la boutique
 * collective de l'AMAP suit la distribution que le bureau annule ou déplace, et une distribution
 * annulée ne prend plus de commandes.
 *
 * Ce qui s'y prouve, par les routes du bureau :
 * 1. la date s'annule, commandes ouvertes ou fermées, et la vente mère passe annulée avec ses filles ;
 * 2. la date se déplace, commandes ouvertes ou fermées, et la vente mère suit ses filles ;
 * 3. une commande réglée refuse toujours les deux gestes, sans rien écrire ;
 * 4. une date annulée passe hors ligne et refuse une commande, une date rétablie reprend la fenêtre
 *    qu'elle avait, et une date fermée le reste ;
 * 5. la vente créée la nuit pour un adhérent sans compte ne bloque pas une date ouverte ;
 * 6. une commande ou un règlement arrivés entre la lecture et le verrou sont pris en compte, que le
 *    bureau annule la date ou que le producteur annule ou reporte sa livraison ;
 * 7. le bureau lit combien de commandes il annule avant de confirmer, et le client sans adresse ;
 * 8. le client d'une commande annulée ou déplacée l'apprend, par un seul e-mail s'il a aussi un panier, le sien ou
 *    celui qu'il partage ;
 * 9. la livraison annulée ou reportée par son producteur, ou reportée par le bureau, prévient de même ;
 * 10. une date qui porte une commande confirmée ne se retire plus à son producteur, ni par lui ni par le
 *     bureau, qui lit pourquoi ; une commande annulée ou un panier non validé ne la retiennent pas ;
 * 11. la commande qui arrive pendant le retrait le fait refuser ;
 * 12. une date ou un producteur que le panneau laissait décocher à son ouverture, et qu'une commande, un
 *     panier signé ou une livraison reportée retient depuis, refuse tout l'enregistrement ; ce qui était
 *     déjà figé à l'ouverture ne refuse rien ;
 * 13. la fiche de la date dit au producteur combien de commandes de la boutique il prépare, avec leur
 *     adresse, sans compter celles qui sont annulées, ni celles d'un autre, ni sous un contrat ;
 * 14. la feuille de la date les dit aussi, à l'écran et imprimée, chez le producteur et au bureau, et ne
 *     tient plus la date pour vide ;
 * 15. le nouveau créneau d'un point de retrait prévient le client qui y retire sa commande, et lui seul
 *     entre deux points ;
 * 16. le bureau comme le producteur lisent qu'une vente réglée retient la date dès le panneau, qui n'annonce
 *     alors ni déduction ni e-mail, et n'a pas de bouton ; le nom du client mène le producteur à sa vente ;
 * 17. le bureau qui rétablit une date, par sa feuille ou par le calendrier, lit combien de commandes de la
 *     boutique restent annulées, sans celle que son client avait annulée avant.
 *
 * Décor : `ShopOrderFixtureTest`.
 *
 * Lancement : dev/test package=amap file=DistributionShopOrder
 */
class DistributionShopOrderTest extends ShopOrderFixtureTest {

	public function testTheBureauCancelsADateTheClientOrderedOn(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		foreach(['ouvertes' => 0, 'fermées' => 1] as $label => $position) {

			$eDistribution = $this->nth($this->cDistribution, $position);
			[$eSaleParent, $eSale] = $this->order($eDistribution);

			$this->setClock($label === 'ouvertes' ? $this->during($eDistribution) : $this->after($eDistribution));
			$this->connect(self::USER);

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]), 'commandes '.$label.' : la date s\'annule');

			$this->assertEquals(Distribution::CANCELED, DistributionLib::getById($eDistribution['id'])['status'], 'commandes '.$label.' : la distribution est annulée');
			$this->assertEquals(\selling\Sale::CANCELED, $this->saleRead($eSale)['preparationStatus'], 'commandes '.$label.' : la commande chez le producteur est annulée');
			$this->assertEquals(\selling\Sale::CANCELED, $this->saleRead($eSaleParent)['preparationStatus'], 'commandes '.$label.' : la commande collective n\'a plus de vente vivante et passe annulée');

		}

	}

	public function testTheBureauMovesADateTheClientOrderedOn(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		foreach(['ouvertes' => 0, 'fermées' => 1] as $label => $position) {

			$eDistribution = $this->nth($this->cDistribution, $position);
			[$eSaleParent, $eSale] = $this->order($eDistribution);

			$this->setClock($label === 'ouvertes' ? $this->during($eDistribution) : $this->after($eDistribution));
			$this->connect(self::USER);

			$day = new \DateTimeImmutable($this->getDeliveryDate($eDistribution))->modify('+1 day')->format('Y-m-d');

			$this->assertEquals([\ReloadAction::class, NULL], $this->move($eDistribution, $day), 'commandes '.$label.' : la date se déplace');

			$this->assertEquals($day, $this->getDeliveryDate($eDistribution), 'commandes '.$label.' : le nouveau jour de la date');

			foreach(['chez le producteur' => $eSale, 'collective' => $eSaleParent] as $sale => $eSaleMoved) {
				$eSaleMoved = $this->saleRead($eSaleMoved);
				$this->assertEquals($day, substr($eSaleMoved['deliveredAt'], 0, 10), 'commandes '.$label.' : la commande '.$sale.' suit le jour');
				$this->assertEquals(\selling\Sale::CONFIRMED, $eSaleMoved['preparationStatus'], 'commandes '.$label.' : la commande '.$sale.' reste confirmée');
			}

		}

	}

	public function testAPaidOrderStillHoldsItsDate(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		[$eSaleParent, $eSale] = $this->order($eDistribution);

		$this->pay($eSale);
		$this->connect(self::USER);

		$day = $this->getDeliveryDate($eDistribution);

		$this->assertEquals([\FailAction::class, 'Distribution::deliveryDate.sales'], $this->move($eDistribution, new \DateTimeImmutable($day)->modify('+1 day')->format('Y-m-d')), 'une commande réglée refuse le déplacement');
		$this->assertEquals([\FailAction::class, 'Distribution::cancel.sales'], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]), 'une commande réglée refuse l\'annulation');

		$this->assertEquals($day, $this->getDeliveryDate($eDistribution), 'le jour n\'a pas bougé');
		$this->assertEquals(Distribution::ACTIVE, DistributionLib::getById($eDistribution['id'])['status'], 'la distribution reste active');
		$this->assertEquals(\shop\Date::ACTIVE, $this->shopDate($eDistribution)['status'], 'la date de boutique reste en ligne');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->saleRead($eSaleParent)['preparationStatus'], 'la commande collective reste confirmée');

	}

	public function testAPaidOrderIsSaidByThePanels(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		[, $eSale] = $this->order($eDistribution);

		$name = $this->orderCustomer($eDistribution)->getName();

		$this->assertTrue(str_contains($this->cancelPanel($eDistribution)->body, 'type="submit"'), 'témoin : le bureau ne peut pas annuler la date avant le règlement');

		$this->pay($eSale);

		$panels = [
			'Cette distribution ne peut pas être annulée. La vente à '.$name.' est réglée.' => $this->cancelPanel($eDistribution),
			'Cette livraison ne peut pas être reportée. La vente à '.$name.' est réglée.' => $this->postponePanel($eDistribution),
			'Cette livraison ne peut pas être annulée. La vente à '.$name.' est réglée. Régularisez-la d\'abord.' => new DistributionHolderUi()->cancel($this->producerRead($eDistribution, 'cancelDelivery')),
			'Cette livraison ne peut pas être reportée. La vente à '.$name.' est réglée. Régularisez-la d\'abord.' => new DistributionHolderUi()->postpone($this->producerRead($eDistribution, 'postponeDelivery'))
		];

		foreach($panels as $sentence => $panel) {

			$text = trim($this->bodyOf($panel));

			$this->assertEquals($sentence, $text, 'le panneau ne dit pas seulement ce qui le retient : '.$text);
			$this->assertFalse(str_contains($panel->body, 'type="submit"'), 'le panneau garde un bouton que la vente réglée refuse : '.$sentence);
			$this->assertEquals(str_contains($sentence, 'Régularisez'), str_contains($panel->body, 'href="'.\selling\SaleUi::url($eSale).'"'), 'le nom ne mène à la vente qu\'au producteur, qui la régularise : '.$sentence);

		}

	}

	public function testTheBureauReadsTheOrdersThatStayCanceled(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionSecond = $this->nth($this->cDistribution, 2);

		[$eSaleParent, $eSale] = $this->order($eDistribution);
		[, $eSaleSecond] = $this->order($this->nth($this->cDistribution, 1));

		// Sans la boutique, dont le décor ne tient qu'un producteur : une commande passée chez deux producteurs y a deux
		// ventes sous la même vente mère.
		\selling\Sale::model()->update($eSaleSecond, ['sharedParent' => $eSaleParent, 'shopDate' => $eSale['shopDate']]);

		// Sans la passe des paiements en ligne abandonnés, qui fait expirer la commande : personne ne l'a annulée.
		[, $eSaleExpired] = $this->order($eDistributionSecond);
		\selling\Sale::model()->update($eSaleExpired, ['preparationStatus' => \selling\Sale::EXPIRED]);

		$this->connect(self::USER);
		$this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id'], $eDistributionSecond['id']]]);

		$this->assertEquals([\selling\Sale::CANCELED, \selling\Sale::CANCELED], [$this->saleRead($eSale)['preparationStatus'], $this->saleRead($eSaleSecond)['preparationStatus']], 'témoin : les deux ventes de la commande ne sont pas annulées');
		$this->assertEquals(\selling\Sale::EXPIRED, $this->saleRead($eSaleExpired)['preparationStatus'], 'témoin : la commande expirée a changé d\'état');
		$this->assertEquals('La distribution fait de nouveau partie du calendrier, mais 1 commande de la boutique reste annulée.', $this->restoreSaid($eDistribution), 'le bureau ne lit pas la commande qui reste annulée');
		$this->assertEquals('La distribution fait de nouveau partie du calendrier.', $this->restoreSaid($eDistributionSecond), 'le bureau lit une commande annulée sur une date qui n\'en avait pas');

	}

	/**
	 * Le client annule sa commande et en passe une autre, puis le bureau annule la distribution : la rétablir en
	 * annonçait deux qui restent annulées, dont celle que son client ne voulait plus.
	 */
	public function testAnOrderItsCustomerCanceledIsNotCounted(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionSecond = $this->nth($this->cDistribution, 1);

		foreach([$eDistribution, $eDistributionSecond] as $eDistributionOrdered) {

			[$eSaleParent, $eSale] = $this->order($eDistributionOrdered);

			$this->assertTrue(\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleParent, $this->saleRead($eSale)]), \selling\Sale::CANCELED) !== FALSE, 'témoin : le client n\'annule pas sa commande');

		}

		$this->setClock(new \DateTime(\Clock::datetime())->modify('+1 minute')->format('Y-m-d H:i:s'));

		[, $eSaleKept] = $this->order($eDistribution);

		$this->connect(self::USER);
		$this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id'], $eDistributionSecond['id']]]);

		$this->assertEquals(\selling\Sale::CANCELED, $this->saleRead($eSaleKept)['preparationStatus'], 'témoin : la commande gardée n\'est pas annulée avec la distribution');
		$this->assertEquals('La distribution fait de nouveau partie du calendrier.', $this->restoreSaid($eDistributionSecond), 'le bureau lit la commande que son client a annulée');

	}

	private function restoreSaid(Distribution $eDistribution): string {

		$action = $this->executePageAction('amap/distribution:doRestoreCollection', ['ids' => [$eDistribution['id']]]);

		return AlertUi::getSuccess(
			new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action),
			new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)
		);

	}

	private function cancelPanel(Distribution $eDistribution): \Panel {

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:cancel', ['id' => $eDistribution['id']]);

		return new DistributionUi()->cancel($data->e, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing);

	}

	private function postponePanel(Distribution $eDistribution): \Panel {

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:postpone', ['id' => $eDistribution['id']]);

		return new DistributionUi()->postpone($data->e, $data->cProducer, $data->eDistributionHolder, $data->datesCreate);

	}

	private function producerRead(Distribution $eDistribution, string $route): DistributionHolder {

		$this->connect($this->userProducer);

		return $this->holderRead($eDistribution, $route);

	}

	public function testACanceledDateTakesNoOrderUntilItIsRestored(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDateBefore = $this->shopDate($eDistribution);

		$this->setClock($this->during($eDistribution));
		$this->connect(self::USER);

		$this->assertEquals(NULL, $this->orderRefused($eDistribution), 'la date ouverte prend une commande');

		$this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]);

		$this->assertEquals(\shop\Date::INACTIVE, $this->shopDate($eDistribution)['status'], 'la date de boutique d\'une distribution annulée est hors ligne');
		$this->assertTrue(str_ends_with((string)$this->orderRefused($eDistribution), '?error=shop\\Date::canNotOrder'), 'la boutique refuse la commande');
		$this->assertEquals(\shop\Date::ACTIVE, $this->shopDate($this->nth($this->cDistribution, 1))['status'], 'la date voisine reste en ligne');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doRestoreCollection', ['ids' => [$eDistribution['id']]]), 'la distribution se rétablit');

		$eDate = $this->shopDate($eDistribution);

		$this->assertEquals([\shop\Date::ACTIVE, $eDateBefore['orderStartAt'], $eDateBefore['orderEndAt']], [$eDate['status'], $eDate['orderStartAt'], $eDate['orderEndAt']], 'la date rétablie reprend sa fenêtre de commande');
		$this->assertEquals(NULL, $this->orderRefused($eDistribution), 'la date rétablie prend de nouveau une commande');

	}

	public function testAClosedDateStaysClosed(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);

		\shop\DateLib::close($this->shopDate($eDistribution));

		$this->connect(self::USER);

		$this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]);

		$this->assertEquals([Distribution::CANCELED, \shop\Date::CLOSED], [DistributionLib::getById($eDistribution['id'])['status'], $this->shopDate($eDistribution)['status']], 'l\'annulation laisse fermée une date déjà fermée');

		$this->executePage('amap/distribution:doRestoreCollection', ['ids' => [$eDistribution['id']]]);

		$this->assertEquals([Distribution::ACTIVE, \shop\Date::CLOSED], [DistributionLib::getById($eDistribution['id'])['status'], $this->shopDate($eDistribution)['status']], 'le rétablissement ne rouvre pas une date fermée');

	}

	public function testTheNightlySaleOfAMemberWithoutAccountHoldsNoDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		// L'adhérent n'a pas de compte, et la passe de la nuit crée ses ventes sans membre connecté
		[, $eDistribution, $cDistribution, $eSubscription] = $this->served();

		$eSale = $this->saleFor($eSubscription, $eDistribution);

		$this->assertTrue($eSale['createdBy']->empty(), 'la vente n\'a pas d\'auteur');
		$this->assertTrue($eSale['customer']['user']->empty(), 'l\'adhérent n\'a pas de compte');

		$this->setClock($this->during($eDistribution));
		$this->connect(self::USER);

		$this->assertTrue($this->shopDate($eDistribution)->acceptOrder(), 'les commandes de la date sont ouvertes');

		$day = new \DateTimeImmutable($this->getDeliveryDate($eDistribution))->modify('+1 day')->format('Y-m-d');

		$this->assertEquals([\ReloadAction::class, NULL], $this->move($eDistribution, $day), 'la date se déplace');
		$this->assertEquals($day, substr($this->saleRead($eSale)['deliveredAt'], 0, 10), 'la vente suit le jour');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]), 'la date s\'annule');
		$this->assertEquals(\selling\Sale::CANCELED, $this->saleRead($eSale)['preparationStatus'], 'la vente est annulée');

	}

	public function testWhatArrivesBeforeTheLockIsReadUnderIt(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistributionOrdered = $this->nth($this->cDistribution, 0);
		$eDistributionPaid = $this->nth($this->cDistribution, 1);

		// La commande arrive après la lecture que la page fait avant le geste
		$cDistributionOrdered = $this->prepared($eDistributionOrdered);
		[, $eSale] = $this->order($eDistributionOrdered);

		$this->connect(self::USER);

		$queries = \Database::capture(fn() => DistributionLib::cancelCollection($cDistributionOrdered));

		$this->assertEquals(\selling\Sale::CANCELED, $this->saleRead($eSale)['preparationStatus'], 'la commande arrivée entre-temps est annulée avec la date');

		$date = $this->findLockOn($queries, \shop\Date::model());
		$sale = $this->findLockOn($queries, \selling\Sale::model());

		$this->assertTrue($date !== NULL and $sale !== NULL and $date < $sale, 'la date de boutique se verrouille avant ses ventes');

		// Les clients à prévenir se relisent sous les verrous de la date : une commande arrivée juste avant
		// eux est annulée, et son client n'est dans aucune lecture d'avant
		[, $eSaleNotified] = $this->order($this->nth($this->cDistribution, 2));
		$cDistributionNotified = $this->prepared($this->nth($this->cDistribution, 2));
		$queries = \Database::capture(fn() => DistributionLib::cancelCollection($cDistributionNotified, TRUE));

		$date = $this->findLockOn($queries, \shop\Date::model());
		$orders = $this->findQuery($queries, fn(string $query) => ($this->isLock($query, \selling\Sale::model()) and str_contains($query, 'm2.subscription IS NULL')));

		$this->assertTrue($date !== NULL and $orders !== NULL and $date < $orders, 'les clients à prévenir se lisent avant le verrou de la date');
		$this->assertCanceled(new \Collection([$eSaleNotified]));

		// Le règlement arrive après cette même lecture
		[, $eSalePaid] = $this->order($eDistributionPaid);

		$this->connect(self::USER);

		$cDistributionPaid = $this->prepared($eDistributionPaid);
		$this->pay($eSalePaid);

		$fw = new \FailWatch();

		DistributionLib::cancelCollection($cDistributionPaid);

		$this->assertTrue($fw->has('Distribution::cancel.sales'), 'le règlement arrivé entre-temps refuse l\'annulation');
		$this->assertEquals(Distribution::ACTIVE, DistributionLib::getById($eDistributionPaid['id'])['status'], 'la distribution reste active');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->saleRead($eSalePaid)['preparationStatus'], 'la commande réglée reste confirmée');

	}

	public function testTheBureauReadsTheOrdersItCancels(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);

		$this->assertFalse(str_contains($this->confirmation($eDistribution), 'commande'), 'témoin : une date sans commande n\'en annonce pas');

		$this->order($eDistribution);

		$confirmation = $this->confirmation($eDistribution);

		$this->assertTrue(str_contains($confirmation, '1 commande de la boutique sera annulée.'), 'la confirmation dit la commande annulée : '.$confirmation);
		$this->assertTrue(str_contains($confirmation, 'Le client et le producteur seront prévenus par e-mail.'), 'la confirmation dit qui est prévenu : '.$confirmation);

		// Le compte n'a plus d'adresse : le bureau est seul à pouvoir prévenir son client
		$this->forgetEmails($eDistribution);

		$confirmation = $this->confirmation($eDistribution);

		$this->assertTrue(str_contains($confirmation, 'Le producteur sera prévenu par e-mail.'), 'la confirmation compte un client sans adresse : '.$confirmation);
		$this->assertTrue(str_contains($confirmation, $this->orderCustomer($eDistribution)->getName().' n\'a pas d\'adresse e-mail et ne reçoit pas ce message.'), 'la confirmation ne nomme pas le client sans adresse : '.$confirmation);

	}

	public function testTheConfirmationAlwaysTellsTheClientAndTheProducer(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$this->order($eDistribution);

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]);

		$this->assertEquals('Distribution::canceledNotified', new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action), 'le message de réussite ne dit pas que des e-mails sont partis');
		$this->assertEquals(2, new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)['sent'], 'le client et le producteur ne reçoivent pas chacun un e-mail');

	}

	public function testTheClientReadsThatTheOrderIsCanceled(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$this->order($eDistribution);

		$c = $this->prepared($eDistribution);
		$sent = DistributionLib::cancelCollection($c, TRUE);
		$mails = $this->mails($c->first());

		$this->assertEquals([$this->emailClient(), $this->emailProducer()], $this->addresses($c->first()), 'l\'annulation écrit à d\'autres que le client et le producteur');
		$this->assertEquals(2, $sent, 'le compte rendu ne dit pas les deux e-mails');

		[$title, $text] = $mails[$this->emailClient()];
		$date = \util\DateUi::textual($eDistribution['shopDate']['deliveryDate'], \util\DateUi::DAY_MONTH);

		$this->assertTrue(str_contains($title.$text, $this->getStructure($this->amap)['name']), 'l\'e-mail du client ne nomme pas l\'AMAP : '.$text);
		$this->assertTrue(str_contains($text, $date), 'l\'e-mail du client ne dit pas la date : '.$text);
		$this->assertTrue(str_contains($text, 'commande'), 'l\'e-mail du client ne dit pas la commande annulée : '.$text);
		$this->assertFalse(str_contains($text, 'panier'), 'le client sans souscription lit qu\'il perd un panier : '.$text);
		$this->assertTrue(str_contains($mails[$this->emailProducer()][1], 'commande'), 'l\'e-mail du producteur ne dit pas la commande annulée : '.$mails[$this->emailProducer()][1]);

	}

	public function testAMemberWithABasketAndAnOrderReadsBothInOneEmail(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$cSale = $this->basketAndOrder($eDistribution);

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:cancel', ['id' => $eDistribution['id']]);
		$panel = $this->bodyOf(new DistributionUi()->cancel($data->e, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing));

		$this->assertTrue(str_contains($panel, '1 commande annulée'), 'le panneau ne dit pas la commande annulée : '.$panel);
		$this->assertTrue(str_contains($panel, 'Prévenir l\'adhérent et le producteur par e-mail'), 'le panneau compte deux fois l\'adhérent qui a une commande : '.$panel);

		$c = $this->prepared($eDistribution);
		DistributionLib::cancelCollection($c, TRUE);
		$mails = $this->mails($c->first());

		$this->assertEquals([$this->emailClient(), $this->emailProducer()], $this->addresses($c->first()), 'l\'adhérent qui a un panier et une commande ne reçoit pas un seul e-mail');
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'panier'), 'l\'e-mail ne dit pas le panier : '.$mails[$this->emailClient()][1]);
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'commande'), 'l\'e-mail ne dit pas la commande : '.$mails[$this->emailClient()][1]);
		$this->assertCanceled($cSale);

	}

	/** Lucie n'a pas de panier à elle : elle devait retirer celui de Léa, et elle a passé une commande. */
	public function testTheSecondMemberWithAnOrderReadsBothInOneEmail(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eSubscription = $this->member('Léa', new \user\User(), 'zztest.lea@example.org');

		$this->connect(self::USER);
		$eCustomerSecond = $this->customer($this->getStructure($this->amap), 'Lucie', $this->getUser($this->userEmployee), $this->emailClient());

		$this->connect($this->userProducer);
		$this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => Subscription::EITHER]);

		$this->order($eDistribution);

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:cancel', ['id' => $eDistribution['id']]);
		$panel = $this->bodyOf(new DistributionUi()->cancel($data->e, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing));

		$this->assertTrue(str_contains($panel, 'Prévenir les 2 adhérents (dont 1 second adhérent) et le producteur par e-mail'), 'le panneau compte aussi Lucie comme cliente de la boutique : '.$panel);

		$c = $this->prepared($eDistribution);
		DistributionLib::cancelCollection($c, TRUE);

		$addresses = $this->addresses($c->first());
		sort($addresses);
		$expected = [$this->emailClient(), 'zztest.lea@example.org', $this->emailProducer()];
		sort($expected);

		$this->assertEquals($expected, $addresses, 'Lucie, qui partage un panier et a une commande, ne reçoit pas un seul e-mail');

		$text = $this->mails($c->first())[$this->emailClient()][1];

		$this->assertTrue(str_contains($text, 'le panier que vous partagez avec') and str_contains($text, 'Votre commande à la boutique est annulée.'), 'l\'e-mail ne dit pas à Lucie le panier et la commande : '.$text);

	}

	/** Le panier est tenu par une fiche, la commande par une autre, et une seule boite reçoit les deux. */
	public function testTwoRecordsWithTheSameAddressReadOneEmail(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);

		$eSubscription = $this->member('Noé', new \user\User(), 'zztest.noe@example.org');
		$this->order($eDistribution);

		// En direct : le formulaire du client porterait aussi son identité, que ce test ne change pas
		\selling\Customer::model()->update($eSubscription['customer'], ['email' => $this->emailClient()]);

		$this->assertFalse($this->orderCustomer($eDistribution)->is($eSubscription['customer']), 'témoin : le panier et la commande sont tenus par la même fiche');

		$c = $this->prepared($eDistribution);
		DistributionLib::cancelCollection($c, TRUE);
		$mails = $this->mails($c->first());

		$this->assertEquals([$this->emailClient(), $this->emailProducer()], $this->addresses($c->first()), 'la même boite reçoit deux e-mails');
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'panier'), 'l\'e-mail ne dit pas le panier : '.$mails[$this->emailClient()][1]);
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'commande'), 'l\'e-mail ne dit pas la commande : '.$mails[$this->emailClient()][1]);

	}

	/**
	 * Le panneau d'une date puis celui de deux dates, quand un adhérent a un panier et une autre personne
	 * une commande : les deux sont prévenus, sauf si le bureau choisit de ne pas le faire.
	 */
	public function testThePanelsNameTheClientsOfTheShop(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionNext = $this->nth($this->cDistribution, 1);

		$this->member('Noé', new \user\User(), 'zztest.noe@example.org');
		$this->order($eDistribution);

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:cancel', ['id' => $eDistribution['id']]);
		$panel = $this->bodyOf(new DistributionUi()->cancel($data->e, $data->cSubscriptionDistributionDeducted, $data->amountDeducted, $data->cSubscriptionDistributionFollowing));

		$this->assertTrue(str_contains($panel, '1 commande annulée'), 'le panneau d\'une date ne dit pas la commande annulée : '.$panel);
		$this->assertTrue(str_contains($panel, 'Prévenir l\'adhérent, le client de la boutique et le producteur par e-mail'), 'le panneau d\'une date ne dit pas que le client est prévenu : '.$panel);

		$path = 'amap/distribution:cancelCollection?ids[]='.$eDistribution['id'].'&ids[]='.$eDistributionNext['id'];
		$panel = $this->renderRoute($path);

		// Le panneau de la page entière y est écrit en JSON
		$this->assertEquals(1, substr_count($panel, trim(json_encode('1 commande annulée'), '"')), 'le panneau de deux dates ne dit pas la commande à la seule date qui la porte : '.$panel);
		$this->assertTrue(str_contains($panel, 'le client de la boutique et le producteur par e-mail'), 'le panneau de deux dates ne dit pas que le client est prévenu : '.$panel);

		$c = $this->prepared($eDistribution);

		$this->assertEquals(0, DistributionLib::cancelCollection($c, FALSE), 'un e-mail part malgré le choix du bureau');
		$this->assertFalse($c->first()->offsetExists('mailsNotified'), 'un e-mail est remis malgré le choix du bureau');

	}

	public function testTheClientLearnsTheNewDay(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$this->order($eDistribution);

		$day = new \DateTimeImmutable($eDistribution['shopDate']['deliveryDate'])->modify('+1 day')->format('Y-m-d');

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/distribution:doUpdate', [
			'id' => $eDistribution['id'],
			'deliveryDate' => $day,
			'slotStart' => '17:00',
			'slotEnd' => '18:30',
			'notify' => '1'
		]);

		$this->assertEquals('Distribution::movedNotified', new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action), 'le déplacement ne prévient personne');
		$this->assertEquals(2, new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)['count'], 'le client et le producteur ne reçoivent pas chacun un e-mail');

	}

	public function testTheProducerCancelsTheOrdersWithTheDelivery(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		[, $eSale] = $this->order($eDistribution);

		$this->connect($this->userProducer);

		$eDistributionHolder = $this->holderRead($eDistribution, 'cancelDelivery');
		$panel = $this->bodyOf(new DistributionHolderUi()->cancel($eDistributionHolder));

		$this->assertTrue(str_contains($panel, '1 commande annulée'), 'le panneau du producteur ne dit pas la commande annulée : '.$panel);
		$this->assertTrue(str_contains($panel, $this->orderCustomer($eDistribution)->getName().' et le bureau de l\'AMAP reçoivent un e-mail.'), 'le panneau du producteur ne nomme pas le client prévenu : '.$panel);

		DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => 'Grêle sur les serres.']);

		$mails = $this->mails($eDistributionHolder);

		$this->assertEquals([$this->emailClient(), $this->emailAmap()], $this->addresses($eDistributionHolder), 'l\'annulation du producteur n\'écrit pas au client puis au bureau');
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'Votre commande chez '), 'le client ne lit pas que sa commande est annulée : '.$mails[$this->emailClient()][1]);
		$this->assertTrue(str_contains($mails[$this->emailAmap()][1], '1 commande de la boutique est annulée.'), 'le bureau ne lit pas la commande annulée : '.$mails[$this->emailAmap()][1]);

		$this->assertCanceled(new \Collection([$eSale]));

	}

	/**
	 * La nuit a créé la vente du panier, puis l'adhérent a commandé : deux ventes de la même date chez le
	 * producteur, que sa livraison annulée emporte toutes les deux.
	 */
	public function testTheProducerCancelsTheBasketAndTheOrderOfTheSameMember(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$cSale = $this->basketAndOrder($eDistribution);

		$this->connect($this->userProducer);

		$eDistributionHolder = $this->holderRead($eDistribution, 'cancelDelivery');
		DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => '']);

		$this->assertCanceled($cSale);

		$mails = $this->mails($eDistributionHolder);

		$this->assertEquals([$this->emailClient(), $this->emailAmap()], $this->addresses($eDistributionHolder), 'l\'adhérent qui a un panier et une commande ne reçoit pas un seul e-mail');
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'panier'), 'l\'e-mail ne dit pas le panier : '.$mails[$this->emailClient()][1]);
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'Votre commande chez '), 'l\'e-mail ne dit pas la commande : '.$mails[$this->emailClient()][1]);

	}

	/** Le même adhérent, quand son producteur reporte : le panier change de jour, la commande est annulée. */
	public function testTheProducerPostponesTheBasketAndCancelsTheOrderOfTheSameMember(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionHost = $this->nth($this->cDistribution, 2);
		$cSale = $this->basketAndOrder($eDistribution);

		$this->connect($this->userProducer);

		$eDistributionHolder = $this->holderRead($eDistribution, 'postponeDelivery', ['postponedTo' => $eDistributionHost['id']]);

		$this->assertEquals([1, 1], [$eDistributionHolder['sales'], $eDistributionHolder['orders']], 'la vente du panier et la commande ne se comptent pas chacune de leur côté');

		DistributionHolderLib::postponeDelivery($eDistributionHolder, ['postponedTo' => $eDistributionHost['id'], 'message' => ''], 'producer');

		$this->assertCanceled($cSale);

		$mails = $this->mails($eDistributionHolder);

		$this->assertEquals([$this->emailClient(), $this->emailAmap()], $this->addresses($eDistributionHolder), 'l\'adhérent qui a un panier et une commande ne reçoit pas un seul e-mail');
		$this->assertTrue(str_contains($mails[$this->emailClient()][1], 'Votre commande chez '), 'l\'e-mail du report ne dit pas la commande annulée : '.$mails[$this->emailClient()][1]);
		$this->assertTrue(str_contains($mails[$this->emailAmap()][1], '1 commande de la boutique est annulée.'), 'le bureau ne lit pas la commande annulée : '.$mails[$this->emailAmap()][1]);

	}

	/**
	 * Le bureau reporte la livraison : l'adhérent garde son panier, le client perd sa commande, et le mot
	 * qu'ils lisent est celui de l'AMAP.
	 */
	public function testAPostponementCancelsTheOrdersAndMovesTheBaskets(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionHost = $this->nth($this->cDistribution, 2);

		$this->member('Noé', new \user\User(), 'zztest.noe@example.org');
		$this->order($eDistribution);

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:postpone', ['id' => $eDistribution['id'], 'producer' => $this->producer($this->eContract)['id'], 'postponedTo' => $eDistributionHost['id']]);
		$eDistributionHolder = $data->eDistributionHolder;
		$panel = $this->bodyOf(new DistributionUi()->postpone($data->e, $data->cProducer, $eDistributionHolder, $data->datesCreate));

		$this->assertEquals([0, 1], [$eDistributionHolder['sales'], $eDistributionHolder['orders']], 'la commande compte parmi les ventes dont le panier change de jour');
		$this->assertTrue(str_contains($panel, '1 commande annulée'), 'le panneau du report ne dit pas la commande annulée : '.$panel);

		DistributionHolderLib::postponeDelivery($eDistributionHolder, ['postponedTo' => $eDistributionHost['id'], 'message' => 'La salle est prise.'], 'amap');

		$mails = $this->mails($eDistributionHolder);

		$this->assertEquals(['zztest.noe@example.org', $this->emailClient(), $this->emailProducer()], $this->addresses($eDistributionHolder), 'le report n\'écrit pas à l\'adhérent, au client et au producteur');

		$client = $mails[$this->emailClient()][1];
		$amap = $this->getStructure($this->amap)['name'];

		$this->assertTrue(str_contains($client, 'Votre commande chez '), 'le client ne lit pas que sa commande est annulée : '.$client);
		$this->assertTrue(str_contains($client, 'Le mot de '.$amap), 'le mot du bureau n\'est pas signé de l\'AMAP : '.$client);
		$this->assertFalse(str_contains($mails['zztest.noe@example.org'][1], 'commande'), 'l\'adhérent sans commande lit qu\'elle est annulée : '.$mails['zztest.noe@example.org'][1]);
		$this->assertTrue(str_contains($mails[$this->emailProducer()][1], '1 commande de la boutique est annulée.'), 'le producteur ne lit pas la commande annulée : '.$mails[$this->emailProducer()][1]);

	}

	/** Le panneau des dates du producteur, tout décoché : seule la date commandée lui reste. */
	public function testAProducerKeepsTheDateAClientOrderedOn(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistributionOrdered = $this->nth($this->cDistribution, 0);
		$eDistributionCanceled = $this->nth($this->cDistribution, 1);
		$eDistributionBasket = $this->nth($this->cDistribution, 2);
		$eDistributionFree = $this->nth($this->cDistribution, 3);

		$this->order($eDistributionOrdered);
		[, $eSaleCanceled] = $this->order($eDistributionCanceled);
		[, $eSaleBasket] = $this->order($eDistributionBasket);

		// Sans `build()` ni le Lib, qui rejouent la boutique et ses e-mails : seul l'état de la vente se lit ici.
		\selling\Sale::model()->update($eSaleCanceled, ['preparationStatus' => \selling\Sale::CANCELED]);
		\selling\Sale::model()->update($eSaleBasket, ['preparationStatus' => \selling\Sale::BASKET]);

		$this->connect($this->userProducer);

		$this->assertEquals([$eDistributionOrdered['id'] => DistributionHolder::ACTIVE], DistributionHolderLib::getLockedByProducer($eProducer), 'le calendrier ne fige pas la date commandée, ou fige une date sans commande confirmée');

		$this->assertEquals(
			[\ViewAction::class, NULL],
			$this->executePage('amap/producer:doUpdateHolder', [
				'id' => $eProducer['id'],
				'distributions' => [],
				'datesFrequency' => '',
				'datesStartAt' => $this->getDeliveryDate($this->cDistribution->first()),
				'datesEndAt' => $this->getDeliveryDate($this->cDistribution->last())
			]),
			'témoin : les dates ne s\'enregistrent pas'
		);

		$this->assertEquals(
			[TRUE, FALSE, FALSE, FALSE],
			array_map(fn(Distribution $eDistribution) => $this->isDesignated($eProducer, $eDistribution), [$eDistributionOrdered, $eDistributionCanceled, $eDistributionBasket, $eDistributionFree]),
			'la date commandée part avec les autres, ou une date sans commande confirmée reste'
		);

	}

	public function testTheDeckOfADateSaysItsOrders(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionCanceled = $this->nth($this->cDistribution, 1);
		$eDistributionFree = $this->nth($this->cDistribution, 2);
		$eDistributionOther = $this->nth($this->cDistribution, 3);

		$eProducerSecond = $this->link($this->structureSecond);
		$this->hold($eProducerSecond, $this->cDistribution, $eDistributionOther);

		$this->order($eDistributionOther, $eProducerSecond['producer']);
		$this->order($eDistribution);
		[, $eSaleCanceled] = $this->order($eDistributionCanceled);

		// Sans `build()` ni le Lib, qui rejouent la boutique et ses e-mails : seul l'état de la vente se lit ici.
		\selling\Sale::model()->update($eSaleCanceled, ['preparationStatus' => \selling\Sale::CANCELED]);

		$deck = $this->deckOf($eProducer, $eDistribution);
		$text = $this->textOf($deck);

		$this->assertTrue(str_contains($text, '1 commande de la boutique'), 'la fiche tait la commande : '.$text);
		$this->assertFalse(str_contains($text, 'Aucun adhérent sur cette date'), 'la fiche dit la date sans personne alors qu\'une commande s\'y prépare');

		$url = \shop\ShopUi::adminDateUrl($eProducer['producer'], $this->shopDate($eDistribution), \shop\Date::PANEL_SALES);
		$this->assertTrue(str_contains(html_entity_decode($deck, ENT_QUOTES), 'href="'.$url.'"'), 'la fiche ne mène pas aux commandes de la date');

		foreach(['annulée' => $eDistributionCanceled, 'absente' => $eDistributionFree, 'passée chez un autre' => $eDistributionOther] as $label => $eDistributionEmpty) {

			$textEmpty = $this->textOf($this->deckOf($eProducer, $eDistributionEmpty));

			$this->assertTrue(str_contains($textEmpty, 'Aucun adhérent sur cette date'), 'commande '.$label.' : la fiche ne dit plus la date sans personne : '.$textEmpty);
			$this->assertFalse(str_contains($textEmpty, 'de la boutique'), 'commande '.$label.' : la fiche en compte une');

		}

		$this->assertFalse(str_contains($this->textOf($this->deckOf($eProducer, $eDistribution, $this->eContract)), 'de la boutique'), 'la fiche bornée à un contrat lui attribue une commande de la boutique');


		$home = $this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id']);
		$this->assertTrue(str_contains($this->textOf($home), '1 commande de la boutique'), 'l\'écran de l\'AMAP tait la commande de la prochaine date');

	}

	/** Ce qui se prépare pour les adhérents reste dit à côté de la commande. */
	public function testTheDeckOfADateSaysItsBasketsAndItsOrders(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistribution = $this->nth($this->cDistribution, 0);

		$this->basketAndOrder($eDistribution);

		$text = $this->textOf($this->deckOf($eProducer, $eDistribution));

		$this->assertTrue(str_contains($text, $this->eProduct['name']), 'la fiche ne dit plus le produit des adhérents : '.$text);
		$this->assertTrue(str_contains($text, '1 commande de la boutique'), 'la fiche tait la commande, ou compte le panier d\'un adhérent : '.$text);

	}

	public function testTheSheetSaysItsOrdersWithoutAnyMember(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionFree = $this->nth($this->cDistribution, 1);

		[$eProducer, $eProducerSecond] = $this->producersScene();

		$name = $eProducer['producer']['name'];
		$nameSecond = $eProducerSecond['producer']['name'];

		$this->order($eDistribution);

		$ordersProducer = '1 commande de la boutique à remettre ce jour-là';
		$ordersAmap = '1 commande de la boutique passée chez '.$name.', à remettre ce jour-là';
		$empty = 'Aucun adhérent à servir ce jour-là';

		$texts = [
			'écran du producteur' => [$this->sheetOf($eDistribution, $eProducer), $ordersProducer],
			'écran du bureau' => [$this->sheetOf($eDistribution), $ordersAmap],
			'feuille imprimée du producteur' => [$this->pdfOf($eDistribution, $eProducer), $ordersProducer],
			'feuille imprimée du bureau' => [$this->pdfOf($eDistribution), $ordersAmap],
			'feuille d\'émargement' => [$this->pdfSigningOf($eDistribution), $ordersAmap]
		];

		foreach($texts as $label => [$text, $orders]) {
			$this->assertEquals(1, substr_count($text, $orders), $label.' : la commande ne se dit pas une fois : '.$text);
			$this->assertFalse(str_contains($text, $empty), $label.' : la date se dit sans personne à servir');
		}

		$this->assertTrue(str_contains($texts['écran du bureau'][0], 'Personne à servir ce jour-là chez '.$nameSecond.'.'), 'le producteur sans commande n\'est plus dit sans personne à servir, ou l\'autre l\'est avec lui : '.$texts['écran du bureau'][0]);
		$this->assertTrue(str_contains($texts['feuille imprimée du bureau'][0], 'Aucun panier à ce point de retrait ce jour-là.'), 'le récapitulatif imprimé dit que personne ne retire rien : '.$texts['feuille imprimée du bureau'][0]);

		foreach([
			'écran du producteur' => $this->sheetOf($eDistributionFree, $eProducer),
			'feuille imprimée du producteur' => $this->pdfOf($eDistributionFree, $eProducer),
			'feuille d\'émargement' => $this->pdfSigningOf($eDistributionFree)
		] as $label => $text) {
			$this->assertTrue(str_contains($text, $empty), $label.' : une date sans commande ni panier ne le dit plus : '.$text);
			$this->assertFalse(str_contains($text, 'de la boutique'), $label.' : une date sans commande en annonce une');
		}

		$this->assertTrue(str_contains($this->pdfOf($eDistributionFree), 'Personne ne retire de produits à ce point de retrait ce jour-là.'), 'le récapitulatif imprimé d\'une date sans commande ne dit plus que personne ne retire rien');

	}

	/** Le panier de l'adhérent garde son rang, et la commande se dit une fois, sans rang à elle. */
	public function testTheSheetSaysItsOrdersBesideTheMembers(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistribution = $this->nth($this->cDistribution, 0);

		$eSaleBasket = $this->basketAndOrder($eDistribution)->first();

		// L'adhérente a un compte : sa fiche chez le producteur, celle de sa vente, en porte le nom.
		$atProducer = \selling\Customer::model()
			->whereId($eSaleBasket['customer'])
			->getValue('name');

		foreach([
			'écran du producteur' => [$this->sheetOf($eDistribution, $eProducer), $atProducer],
			'écran du bureau' => [$this->sheetOf($eDistribution), 'Léa'],
			'feuille imprimée du producteur' => [$this->pdfOf($eDistribution, $eProducer), $atProducer],
			'feuille d\'émargement' => [$this->pdfSigningOf($eDistribution), 'Léa']
		] as $label => [$text, $name]) {
			$this->assertTrue(str_contains($text, $name), $label.' : l\'adhérente n\'y est plus : '.$text);
			$this->assertEquals(1, substr_count($text, '1 commande de la boutique'), $label.' : la commande ne se dit pas une fois : '.$text);
		}

	}

	/** Un producteur qui n'a que des commandes, à côté d'un autre qui sert un adhérent. */
	public function testTheSheetNamesTheProducerWhoOnlyHasOrders(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);

		$this->member('Noé', new \user\User(), 'zztest.noe@example.org');

		[$eProducer, $eProducerSecond] = $this->producersScene();

		$nameSecond = $eProducerSecond['producer']['name'];
		$idle = ['écran' => 'Personne à servir ce jour-là chez '.$nameSecond.'.', 'récapitulatif' => 'Personne à servir chez '.$nameSecond.'.'];

		foreach(['écran' => $this->sheetOf($eDistribution), 'récapitulatif' => $this->pdfOf($eDistribution)] as $label => $text) {
			$this->assertTrue(str_contains($text, $idle[$label]), $label.' : le second producteur, sans panier ni commande, ne se dit pas sans personne à servir : '.$text);
		}

		$this->order($eDistribution, $eProducerSecond['producer']);

		foreach(['écran' => $this->sheetOf($eDistribution), 'récapitulatif' => $this->pdfOf($eDistribution)] as $label => $text) {
			$this->assertFalse(str_contains($text, $idle[$label]), $label.' : le producteur qui a une commande se dit sans personne à servir');
			$this->assertEquals(1, substr_count($text, '1 commande de la boutique passée chez '.$nameSecond.', à remettre ce jour-là'), $label.' : sa commande ne se dit pas une fois : '.$text);
		}

		$this->assertFalse(str_contains($this->sheetOf($eDistribution, $eProducer), 'de la boutique'), 'la feuille d\'un producteur dit la commande d\'un autre');

	}

	/** Le panneau des producteurs d'une date, où un second producteur sans commande se décoche. */
	public function testTheBureauKeepsAProducerAClientOrderedFrom(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistribution = $this->nth($this->cDistribution, 0);

		$eProducerSecond = $this->link($this->structureSecond);
		$this->hold($eProducerSecond, $this->cDistribution, $eDistribution);

		$this->order($eDistribution);
		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:updateHolders', ['id' => $eDistribution['id']]);
		$cProducer = $data->cProducer;

		$this->assertEquals(
			[[TRUE, TRUE], [TRUE, FALSE]],
			[
				[$cProducer[$eProducer['id']]['isHeld'], $cProducer[$eProducer['id']]['isLocked']],
				[$cProducer[$eProducerSecond['id']]['isHeld'], $cProducer[$eProducerSecond['id']]['isLocked']]
			],
			'le producteur chez qui un client a commandé se décoche, ou celui qui n\'a rien vendu ne se décoche plus'
		);

		$panel = $this->bodyOf(new DistributionUi()->updateHolders($data->e, $cProducer));

		$this->assertEquals(1, substr_count($panel, 'Des clients y ont passé une commande'), 'le bureau ne lit pas ce qui retient le producteur : '.$panel);

		// Tout décoché par un POST forgé, la case grisée comprise
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doUpdateHolders', ['id' => $eDistribution['id'], 'producers' => []]), 'témoin : le bureau n\'enregistre pas');

		$this->assertEquals(
			[TRUE, FALSE],
			[$this->isDesignated($eProducer, $eDistribution), $this->isDesignated($eProducerSecond, $eDistribution)],
			'le bureau retire le producteur chez qui un client a commandé, ou garde l\'autre'
		);

	}

	/**
	 * Le client commande une fois les désignations lues, avant que la date de boutique se verrouille : la
	 * collection des dates cochées est ce que le retrait relit entre les deux.
	 */
	public function testAnOrderPlacedDuringTheWithdrawalRefusesIt(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistribution = $this->nth($this->cDistribution, 0);

		$cDistributionKept = new class extends \Collection {

			public ?\Closure $arrival = NULL;

			public function offsetExists(mixed $key): bool {

				if($this->arrival !== NULL) {

					$arrival = $this->arrival;
					$this->arrival = NULL;
					$arrival();

				}

				return parent::offsetExists($key);

			}

		};

		$cDistributionKept->arrival = function() use($eDistribution): void {

			$this->order($eDistribution);
			$this->connect($this->userProducer);

		};

		$this->connect($this->userProducer);

		$refusal = NULL;

		try {
			DistributionHolderLib::synchronizeByProducer($eProducer, new \Collection([$eDistribution['id'] => $eDistribution]), $cDistributionKept);
		} catch(\FailAction $action) {
			$refusal = array_column($action->getFailWatch()->get(), 1);
		}

		$this->assertEquals(['DistributionHolder::distribution.ordered'], $refusal, 'la date se retire sous la commande qui vient d\'arriver');

	}

	/** Le producteur a ouvert ses dates, un client commande, puis il décoche la date commandée et une date libre. */
	public function testAnOrderPlacedWhileTheDatesAreOpenRefusesTheSave(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistributionOrdered = $this->nth($this->cDistribution, 0);
		$eDistributionFree = $this->nth($this->cDistribution, 3);

		$this->connect($this->userProducer);
		$fields = $this->openDates($eProducer);

		$this->order($eDistributionOrdered);
		$this->connect($this->userProducer);

		$this->assertDatesRefused('ordered', $eProducer, $fields, $eDistributionFree, $eDistributionOrdered);

	}

	/** Le même écart quand un adhérent s'engage : la date lui est due comme la commande l'est au client. */
	public function testABasketSignedWhileTheDatesAreOpenRefusesTheSave(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);

		$this->connect($this->userProducer);
		$fields = $this->openDates($eProducer);

		$this->member('Noé', $this->getUser($this->userEmployee), 'zztest.noe@example.org');
		$this->connect($this->userProducer);

		$this->assertDatesRefused('subscribed', $eProducer, $fields, $this->nth($this->cDistribution, 1));

	}

	/** Une livraison reportée vers la date a été annoncée aux adhérents : le retrait la leur reprendrait. */
	public function testADeliveryPostponedWhileTheDatesAreOpenRefusesTheSave(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionHost = $this->nth($this->cDistribution, 5);

		// La date d'accueil reste hors du contrat : aucun panier signé ne la retient déjà.
		$this->tune($this->eContract, ['endAt' => $this->getDeliveryDate($this->nth($this->cDistribution, 2))]);
		$this->member('Noé', $this->getUser($this->userEmployee), 'zztest.noe@example.org');

		$this->connect($this->userProducer);
		$fields = $this->openDates($eProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/index:doPostponeDelivery', [
			'id' => $this->structureFirst,
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id'],
			'postponedTo' => $eDistributionHost['id'],
			'message' => ''
		]), 'témoin : la livraison ne se reporte pas');

		$this->assertDatesRefused('hosting', $eProducer, $fields, $eDistributionHost);

	}

	/**
	 * Ce qui était figé à l'ouverture n'est pas posté, et la date libre part : la liste des dates
	 * décochables ne porte qu'elles, et ce qu'un POST forgé y met ne refuse rien.
	 */
	public function testADateLockedFromTheStartRefusesNothing(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eProducer = $this->producer($this->eContract);
		$eDistributionOrdered = $this->nth($this->cDistribution, 0);
		$eDistributionFree = $this->nth($this->cDistribution, 3);

		$this->order($eDistributionOrdered);
		$this->connect($this->userProducer);

		$fields = $this->openDates($eProducer);

		$this->assertEquals(
			[FALSE, TRUE],
			[
				in_array((string)$eDistributionOrdered['id'], $fields['distributionsOpen'], TRUE),
				in_array((string)$eDistributionFree['id'], $fields['distributionsOpen'], TRUE)
			],
			'la date commandée dès l\'ouverture se dit décochable, ou la date libre ne le dit pas'
		);

		$fields['distributionsOpen'] = [...$fields['distributionsOpen'], ['x' => ['y']], 'zz', '999999999', ''];

		$this->assertEquals([\ViewAction::class, NULL], $this->saveDates($eProducer, $fields, $eDistributionFree), 'une date figée dès l\'ouverture refuse l\'enregistrement');

		$this->assertEquals(
			[TRUE, FALSE],
			[$this->isDesignated($eProducer, $eDistributionOrdered), $this->isDesignated($eProducer, $eDistributionFree)],
			'la date commandée part, ou la date décochée reste'
		);

	}

	/** Le bureau a ouvert les producteurs de la date, un client commande chez l'un, puis il décoche les deux. */
	public function testAnOrderPlacedWhileTheProducersAreOpenRefusesTheSave(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		[$eProducer, $eProducerSecond, $eDistribution] = $this->producersScene();

		$fields = $this->openProducers($eDistribution);

		$this->order($eDistribution);
		$this->connect(self::USER);

		$this->assertProducersRefused('ordered', $eDistribution, $fields, $eProducer, $eProducerSecond);

		// La même date rouverte : la case du producteur est figée, et le second se décoche.
		$fields = $this->openProducers($eDistribution);

		$this->assertEquals([(string)$eProducerSecond['id']], $fields['producersOpen'], 'le panneau rouvert dit décochable le producteur chez qui un client a commandé');
		$this->assertEquals([\ReloadAction::class, NULL], $this->saveProducers($eDistribution, $fields, $eProducerSecond), 'un producteur figé dès l\'ouverture refuse l\'enregistrement');
		$this->assertEquals(
			[TRUE, FALSE],
			[$this->isDesignated($eProducer, $eDistribution), $this->isDesignated($eProducerSecond, $eDistribution)],
			'le producteur chez qui un client a commandé part, ou celui que le bureau décoche reste'
		);

	}

	public function testABasketSignedWhileTheProducersAreOpenRefusesTheSave(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		[$eProducer, $eProducerSecond, $eDistribution] = $this->producersScene();

		$fields = $this->openProducers($eDistribution);

		$this->member('Noé', $this->getUser($this->userEmployee), 'zztest.noe@example.org');
		$this->connect(self::USER);

		$this->assertProducersRefused('subscribed', $eDistribution, $fields, $eProducer, $eProducerSecond);

	}

	/**
	 * Le client commande une fois les producteurs relus par la page, avant le verrou : la phrase est celle du
	 * panneau du bureau, qui décoche un producteur et non une date.
	 */
	public function testAnOrderPlacedDuringTheBureausWithdrawalNamesTheProducer(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		[$eProducer, , $eDistribution] = $this->producersScene();

		$cProducer = DistributionHolderLib::getChoicesByDistribution($eDistribution);

		$this->assertFalse($cProducer[$eProducer['id']]['isLocked'], 'témoin : le producteur est déjà figé');

		$this->order($eDistribution);
		$this->connect(self::USER);

		$refusal = NULL;

		try {
			DistributionHolderLib::synchronizeByDistribution($eDistribution, $cProducer, new \Collection(), $cProducer);
		} catch(\FailAction $action) {
			$refusal = array_column($action->getFailWatch()->get(), 1);
		}

		$this->assertEquals(['DistributionHolder::producer.ordered'], $refusal, 'le producteur se retire sous la commande qui vient d\'arriver, ou le bureau lit la phrase du producteur');

	}

	/** Le client commande pendant l'annulation : sa commande part avec les autres, et il l'apprend. */
	public function testTheProducerCancelsAnOrderPlacedDuringTheGesture(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);

		$this->connect($this->userProducer);
		$eDistributionHolder = $this->holderRead($eDistribution, 'cancelDelivery');

		$this->assertEquals(0, $eDistributionHolder['orders'], 'témoin : la date porte déjà une commande');

		$eDistributionHolder = $this->interrupted($eDistributionHolder, $eDistribution, $eSale);
		$queries = \Database::capture(fn() => DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => '']));

		$this->assertCanceled(new \Collection([$eSale]));
		$this->assertEquals([$this->emailClient(), $this->emailAmap()], $this->addresses($eDistributionHolder), 'le client de la commande arrivée entre-temps n\'apprend pas qu\'elle est annulée');

		$this->assertDateLockedFirst($queries);

	}

	/** Le même écart au report, que le producteur ou le bureau décide. */
	public function testAPostponementCancelsAnOrderPlacedDuringTheGesture(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistribution, 0);
		$eDistributionHost = $this->nth($this->cDistribution, 2);

		$this->connect($this->userProducer);
		$eDistributionHolder = $this->holderRead($eDistribution, 'postponeDelivery', ['postponedTo' => $eDistributionHost['id']]);

		$this->assertEquals(0, $eDistributionHolder['orders'], 'témoin : la date porte déjà une commande');

		$eDistributionHolder = $this->interrupted($eDistributionHolder, $eDistribution, $eSale);
		$queries = \Database::capture(fn() => DistributionHolderLib::postponeDelivery($eDistributionHolder, ['postponedTo' => $eDistributionHost['id'], 'message' => ''], 'producer'));

		$this->assertCanceled(new \Collection([$eSale]));
		$this->assertEquals([$this->emailClient(), $this->emailAmap()], $this->addresses($eDistributionHolder), 'le client de la commande arrivée entre-temps n\'apprend pas qu\'elle est annulée');

		$this->assertDateLockedFirst($queries);

	}

	/** Une commande réglée ne s'annule pas : arrivée après la première lecture, elle partirait avec la livraison. */
	public function testAnOrderPaidDuringTheGestureRefusesIt(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$eDistributionCanceled = $this->nth($this->cDistribution, 0);
		$eDistributionPostponed = $this->nth($this->cDistribution, 1);
		$eDistributionHost = $this->nth($this->cDistribution, 3);

		$this->connect($this->userProducer);

		$gestures = [
			'DistributionHolder::cancel.sales' => [
				$eDistributionCanceled,
				$this->holderRead($eDistributionCanceled, 'cancelDelivery'),
				fn(DistributionHolder $eDistributionHolder) => DistributionHolderLib::cancelDelivery($eDistributionHolder, ['message' => ''])
			],
			'DistributionHolder::postpone.sales' => [
				$eDistributionPostponed,
				$this->holderRead($eDistributionPostponed, 'postponeDelivery', ['postponedTo' => $eDistributionHost['id']]),
				fn(DistributionHolder $eDistributionHolder) => DistributionHolderLib::postponeDelivery($eDistributionHolder, ['postponedTo' => $eDistributionHost['id'], 'message' => ''], 'producer')
			]
		];

		foreach($gestures as $refusalExpected => [$eDistribution, $eDistributionHolder, $gesture]) {

			$refusal = NULL;

			try {
				$gesture($this->interrupted($eDistributionHolder, $eDistribution, $eSale, isPaid: TRUE));
			} catch(\FailAction $action) {
				$refusal = array_column($action->getFailWatch()->get(), 1);
			}

			$this->assertEquals([$refusalExpected], $refusal, 'la livraison emporte une commande que le client vient de régler');
			$this->assertEquals(\selling\Sale::CONFIRMED, $this->saleRead($eSale)['preparationStatus'], 'la commande réglée est annulée');
			$this->assertTrue($this->isDesignated($this->producer($this->eContract), $eDistribution), 'la livraison refusée quitte la date');

		}

	}

	/** L'adresse où la boutique renvoie qui commande sur cette date, NULL quand elle prend la commande. */
	private function orderRefused(Distribution $eDistribution): ?string {

		$data = new \stdClass();
		$data->eShop = \shop\ShopLib::getById($this->shop($this->getStructure($this->amap))['id']);
		$data->eDate = $this->shopDate($eDistribution);

		try {
			\shop\ShopPublicLib::validateOrder($data);
		} catch(\RedirectAction $action) {
			return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
		}

		return NULL;

	}

	private function move(Distribution $eDistribution, string $day): array {

		return $this->executePage('amap/distribution:doUpdate', [
			'id' => $eDistribution['id'],
			'deliveryDate' => $day,
			'slotStart' => '17:00',
			'slotEnd' => '18:30',
			'notify' => '0'
		]);

	}

	/** Les dates telles que la page les lit avant d'annuler. */
	private function prepared(Distribution $eDistribution): \Collection {

		$this->connect(self::USER);

		$cDistribution = DistributionLib::getByIds([$eDistribution['id']]);

		$fw = new \FailWatch();
		DistributionLib::prepareCancelCollection($cDistribution);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('annulation refusée : '.json_encode($fw->get())));

		return $cDistribution;

	}

	/** Une vente réglée, écrite en direct : ce test n'éprouve que l'état que lit `hasSuccessfulPayment()`. */
	private function pay(\selling\Sale $eSale): void {
		\selling\Sale::model()->update($eSale, ['paymentStatus' => \selling\Sale::PAID]);
	}

	private function saleFor(Subscription $eSubscription, Distribution $eDistribution): \selling\Sale {

		$eCustomerProducer = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['customerProducer'];

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDistribution['shopDate'])
			->whereCustomer($eCustomerProducer)
			->get();

	}

	/**
	 * La même personne a son panier, dont la nuit a créé la vente, puis une commande passée sur la boutique.
	 *
	 * @return \Collection les deux ventes du producteur
	 */
	private function basketAndOrder(Distribution $eDistribution): \Collection {

		$eSubscription = $this->member('Léa', $this->getUser($this->userEmployee), $this->emailClient());
		$during = $this->during($eDistribution);

		$this->setClock($this->opening($eDistribution, -3).' 01:00:00');
		$this->run($this->cDistribution);

		$eSaleBasket = $this->saleFor($eSubscription, $eDistribution);

		$this->setClock($during);
		[, $eSaleOrder] = $this->order($eDistribution);

		$this->assertTrue($eSaleBasket->notEmpty() and $eSaleOrder->notEmpty() and $eSaleBasket->is($eSaleOrder) === FALSE, 'témoin : le panier et la commande ne font pas deux ventes');

		return new \Collection([$eSaleBasket, $eSaleOrder]);

	}

	/**
	 * La même livraison, sur laquelle un client commande pendant le geste : le geste écrit l'état qu'elle
	 * va prendre une fois sa première lecture des ventes faite, avant de verrouiller quoi que ce soit.
	 *
	 * @param ?\selling\Sale $eSale reçoit la commande quand elle arrive
	 */
	private function interrupted(DistributionHolder $eDistributionHolder, Distribution $eDistribution, ?\selling\Sale &$eSale, bool $isPaid = FALSE): DistributionHolder {

		$eDistributionHolderInterrupted = new class extends DistributionHolder {

			public ?\Closure $arrival = NULL;

			public function offsetSet(mixed $key, mixed $value): void {

				if($key === 'status' and $this->arrival !== NULL) {

					$arrival = $this->arrival;
					$this->arrival = NULL;
					$arrival();

				}

				parent::offsetSet($key, $value);

			}

		};

		$eDistributionHolderInterrupted->merge($eDistributionHolder->getArrayCopy());

		$eSale = new \selling\Sale();

		$eDistributionHolderInterrupted->arrival = function() use($eDistribution, &$eSale, $isPaid): void {

			[, $eSale] = $this->order($eDistribution);

			if($isPaid) {
				$this->pay($eSale);
			}

			$this->connect($this->userProducer);

		};

		return $eDistributionHolderInterrupted;

	}

	/** Les ventes se lisent sous le verrou de leur date de boutique, l'ordre de `DistributionLib::lockAmap()`. */
	private function assertDateLockedFirst(array $queries): void {

		$date = $this->findLockOn($queries, \shop\Date::model());
		$sale = $this->findLockOn($queries, \selling\Sale::model());

		$this->assertTrue($date !== NULL and $sale !== NULL and $date < $sale, 'la date de boutique ne se verrouille pas avant ses ventes');

	}

	/** Le producteur est encore désigné sur la date, relu en base. */
	private function isDesignated(Producer $eProducer, Distribution $eDistribution): bool {

		return DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->whereStatus(DistributionHolder::ACTIVE)
			->exists();

	}

	private function assertCanceled(\Collection $cSale): void {

		foreach($cSale as $eSale) {
			$this->assertEquals(\selling\Sale::CANCELED, $this->saleRead($eSale)['preparationStatus'], 'une vente de la date annulée reste à préparer');
		}

	}

	private function emailClient(): string {
		return $this->getUser($this->userEmployee)['email'];
	}

	private function emailProducer(): string {
		return \structure\StructureLib::getById($this->structureFirst)['legalEmail'];
	}

	private function emailAmap(): string {
		return \structure\StructureLib::getById($this->amap)['legalEmail'];
	}

	/** La personne qui a passé la commande de cette date, telle que la fonctionnalité la nomme. */
	private function orderCustomer(Distribution $eDistribution): \selling\Customer {

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);
		DistributionLib::fillOrders(new \Collection([$eDistributionRead['id'] => $eDistributionRead]));

		return $eDistributionRead['cCustomerOrder']->empty() ? $eDistributionRead['cCustomerOrderUnreachable']->first() : $eDistributionRead['cCustomerOrder']->first();

	}

	/**
	 * La fiche de la personne qui a commandé perd son adresse, en direct : le formulaire du client
	 * porterait aussi son identité, que ce test ne change pas.
	 */
	private function forgetEmails(Distribution $eDistribution): void {
		\selling\Customer::model()->update($this->orderCustomer($eDistribution), ['email' => NULL]);
	}

	/** La confirmation du disque « Annuler » de cette date, telle que la page des distributions la rend. */
	private function confirmation(Distribution $eDistribution): string {

		$this->connect(self::USER);

		$html = $this->renderView('ferme/'.$this->amap.'/distributions', 'amap/distribution', '/ferme/{id}/distributions');

		if(preg_match('/data-ajax="\/amap\/distribution:doCancelCollection" post-ids="'.$eDistribution['id'].'" data-confirm="([^"]*)"/', $html, $matches) === 0) {
			return '';
		}

		return html_entity_decode($matches[1], ENT_QUOTES);

	}

	/** La livraison du producteur sur cette date, telle que son panneau la lit. */
	private function holderRead(Distribution $eDistribution, string $route, array $input = []): DistributionHolder {

		$eProducer = $this->producer($this->eContract);

		return $this->viewData('amap/index:'.$route, ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id']] + $input)->eDistributionHolder;

	}

	/** Le contenu remis à chaque adresse, dans l'ordre des envois. */
	private function mails(Distribution|DistributionHolder $e): array {
		return array_column($e['mailsNotified'], 1, 0);
	}

	/** Une adresse par e-mail envoyé, que `mails()` confondrait si elle en recevait deux. */
	private function addresses(Distribution|DistributionHolder $e): array {
		return array_column($e['mailsNotified'], 0);
	}

	/**
	 * Deux producteurs tiennent la première date, et le premier seul a un contrat.
	 *
	 * @return array{0: Producer, 1: Producer, 2: Distribution} la date telle que la page la lit
	 */
	private function producersScene(): array {

		$eDistribution = $this->nth($this->cDistribution, 0);

		$eProducerSecond = $this->link($this->structureSecond);
		$this->hold($eProducerSecond, $this->cDistribution, $eDistribution);

		$this->connect(self::USER);

		return [$this->producer($this->eContract), $eProducerSecond, $this->viewData('amap/distribution:updateHolders', ['id' => $eDistribution['id']])->e];

	}

	/** Les champs du panneau « Choisir les dates », tel qu'il s'ouvre. */
	private function openDates(Producer $eProducer): array {

		$data = $this->viewData('amap/producer:updateHolder', ['id' => $eProducer['id']]);

		return $this->fieldsOf(new DistributionUi()->updateHolder($data->e, $data->calendar)->body);

	}

	/** Les champs du panneau « Choisir des producteurs » de la date, tel qu'il s'ouvre. */
	private function openProducers(Distribution $eDistribution): array {

		$data = $this->viewData('amap/distribution:updateHolders', ['id' => $eDistribution['id']]);

		return $this->fieldsOf(new DistributionUi()->updateHolders($data->e, $data->cProducer)->body);

	}

	/** Ce que le navigateur enverrait des listes d'un formulaire : ni case grisée, ni case décochée. */
	private function fieldsOf(string $html): array {

		$dom = new \DOMDocument();
		@$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

		$fields = ['distributions' => [], 'distributionsOpen' => [], 'producers' => [], 'producersOpen' => []];

		foreach($dom->getElementsByTagName('input') as $input) {

			// `distributions[]` d'un côté, `producers[<id>]` de l'autre.
			[$name] = explode('[', $input->getAttribute('name'));

			if(
				array_key_exists($name, $fields) === FALSE or
				$input->hasAttribute('disabled') or
				($input->getAttribute('type') === 'checkbox' and $input->hasAttribute('checked') === FALSE)
			) {
				continue;
			}

			$fields[$name][] = $input->getAttribute('value');

		}

		return $fields;

	}

	/** Enregistre le panneau des dates, moins celles décochées. */
	private function saveDates(Producer $eProducer, array $fields, Distribution ...$unchecked): array {

		return $this->executePage('amap/producer:doUpdateHolder', [
			'id' => $eProducer['id'],
			'distributions' => array_values(array_diff($fields['distributions'], array_map(fn(Distribution $eDistribution) => (string)$eDistribution['id'], $unchecked))),
			'distributionsOpen' => $fields['distributionsOpen'],
			'datesFrequency' => '',
			'datesStartAt' => $this->getDeliveryDate($this->cDistribution->first()),
			'datesEndAt' => $this->getDeliveryDate($this->cDistribution->last())
		]);

	}

	/** Enregistre le panneau des producteurs de la date, moins ceux décochés. */
	private function saveProducers(Distribution $eDistribution, array $fields, Producer ...$unchecked): array {

		return $this->executePage('amap/distribution:doUpdateHolders', [
			'id' => $eDistribution['id'],
			'producers' => array_values(array_diff($fields['producers'], array_map(fn(Producer $eProducer) => (string)$eProducer['id'], $unchecked))),
			'producersOpen' => $fields['producersOpen']
		]);

	}

	/**
	 * L'enregistrement des dates se refuse avant tout retrait. Le refus défait ce que le geste a écrit : ce qui
	 * serait parti se lit dans les requêtes, plus en base.
	 */
	private function assertDatesRefused(string $reason, Producer $eProducer, array $fields, Distribution ...$unchecked): void {

		foreach($unchecked as $eDistribution) {
			$this->assertTrue(in_array((string)$eDistribution['id'], $fields['distributions'], TRUE), 'témoin : le panneau ouvert ne laisse pas décocher la date '.$this->getDeliveryDate($eDistribution));
		}

		$outcome = [];
		$queries = \Database::capture(function() use(&$outcome, $eProducer, $fields, $unchecked) {
			$outcome = $this->saveDates($eProducer, $fields, ...$unchecked);
		});

		$this->assertEquals([\FailAction::class, 'DistributionHolder::distribution.'.$reason], $outcome, 'le producteur n\'apprend pas que la date lui reste');
		$this->assertTrue($this->findQuery($queries, fn(string $query): bool => str_starts_with(ltrim($query), 'DELETE')) === NULL, 'une date part avant le refus');

	}

	/** Le refus du bureau passe avant toute écriture : la base se relit. */
	private function assertProducersRefused(string $reason, Distribution $eDistribution, array $fields, Producer $eProducer, Producer $eProducerSecond): void {

		$this->assertEquals([(string)$eProducer['id'], (string)$eProducerSecond['id']], $fields['producers'], 'témoin : le panneau ouvert ne laisse pas décocher les deux producteurs');

		$this->assertEquals([\FailAction::class, 'DistributionHolder::producer.'.$reason], $this->saveProducers($eDistribution, $fields, $eProducer, $eProducerSecond), 'le bureau n\'apprend pas que le producteur garde la date');

		$this->assertEquals(
			[TRUE, TRUE],
			[$this->isDesignated($eProducer, $eDistribution), $this->isDesignated($eProducerSecond, $eDistribution)],
			'un producteur part alors que l\'enregistrement est refusé'
		);

	}

	/** Ce que la fiche d'une date montre au producteur, par la route qui l'ouvre. */
	private function deckOf(Producer $eProducer, Distribution $eDistribution, Contract $eContract = new Contract()): string {

		$this->connect($this->userProducer);

		$get = [
			'id' => $eProducer['producer']['id'],
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id']
		];

		if($eContract->notEmpty()) {
			$get['contract'] = $eContract['id'];
		}

		$data = $this->viewData('amap/index:heldDeck', $get);

		return new DistributionUi()->getHeldDeck($data->eProducer, $data->eDistribution, $data->eContract);

	}

	private function pdfOf(Distribution $eDistribution, Producer $eProducer = new Producer()): string {

		$data = $this->pdfData($this->getStructure($this->amap), $eDistribution, $eProducer);

		return $this->textOf(new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected));

	}

	private function pdfSigningOf(Distribution $eDistribution): string {

		$data = $this->pdfData($this->getStructure($this->amap), $eDistribution, signing: TRUE);

		return $this->textOf(new SheetUi()->getPdfSigning($data->eDistribution, $data->cProducer));

	}

	private function bodyOf(\Panel $panel): string {
		return $this->textOf($panel->body);
	}

	public function testTheNewSlotOfAPointTellsTheClientWhoCollectsThere(): void {

		if($this->orderScene() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);
		$ePointHall = $this->pointNamed($eStructureAmap, 'zzTest Halle ');

		$eDistribution = $this->nth($this->cDistribution, 0);
		$this->carry(new \Collection([$eDistribution]), $this->ePoint, $ePointHall);

		[, $eSale] = $this->order($eDistribution);

		// Sans `build()` : `order()` laisse la commande sans point, et son choix n'est pas ce qui s'éprouve
		\selling\Sale::model()->update($eSale, ['shopPoint' => $this->ePoint]);

		$this->connect(self::USER);

		$told = function(\shop\Point $ePoint) use($eStructureAmap): array {

			$ePointRead = \shop\PointLib::getById($ePoint['id']);
			$ePointRead['slotStart'] = '16:00:00';
			$ePointRead['slotEnd'] = '17:00:00';

			return array_column(DistributionLib::getSlotCollectionMails($eStructureAmap, DistributionLib::preparePointSlot($ePointRead)), 0);

		};

		$this->assertTrue(in_array($this->emailClient(), $told($this->ePoint)), 'le client n\'apprend pas le nouveau créneau du point où il retire');
		$this->assertFalse(in_array($this->emailClient(), $told($ePointHall)), 'le client apprend le créneau d\'un point où il ne va pas');

		$panel = html_entity_decode($this->flatten($this->pointPanel($this->ePoint)), ENT_QUOTES);
		$panelHall = html_entity_decode($this->flatten($this->pointPanel($ePointHall)), ENT_QUOTES);

		$this->assertTrue(str_contains($panel, 'Prévenir le client de la boutique et le producteur par e-mail'), 'le panneau du point ne compte pas le client : '.$panel);
		$this->assertFalse(str_contains($panelHall, 'client de la boutique'), 'le panneau de l\'autre point compte le client : '.$panelHall);

	}

	private function pointPanel(\shop\Point $ePoint): string {
		return new \shop\PointUi()->update($this->viewData('shop/point:update', ['id' => $ePoint['id']])->e)->body;
	}

	/** Une heure après la fermeture des commandes de la date. */
	private function after(Distribution $eDistribution): string {
		return new \DateTimeImmutable($this->shopDate($eDistribution)['orderEndAt'])->modify('+1 hour')->format('Y-m-d H:i:s');
	}

}
?>
