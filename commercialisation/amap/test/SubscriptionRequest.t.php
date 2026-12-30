<?php
namespace amap;

/**
 * La demande de changement de formule de l'adhérent titulaire, sur sa souscription signée (G9-22 T1),
 * la réponse du producteur (G9-22 T2) et la signature de la nouvelle souscription (G9-22 T3).
 *
 * Ce qui s'y prouve :
 * 1. le titulaire demande une autre formule du contrat : la demande attend, part de la prochaine
 *    distribution et garde ses parts ; une seconde demande est refusée tant que la première attend,
 *    même envoyée en même temps qu'elle, il la retire, et une demande retirée ne se retire pas deux
 *    fois ;
 * 2. la formule demandée est une autre formule du contrat, jamais la sienne ;
 * 3. ni le producteur, ni le bureau, ni le second adhérent ne demandent ni ne retirent (H8) ;
 * 4. le délai du contrat borne la demande, et un contrat sans délai ne la propose pas (H2) ; une
 *    commande par date n'a pas de formule à changer ;
 * 5. la fiche du titulaire porte le geste, puis la demande en attente avec
 *    son retrait ; celle du second adhérent porte la demande sans le retrait ;
 * 6. le panneau de signature se rend avec et sans délai de changement au contrat ;
 * 7. le producteur accepte : la nouvelle souscription naît en brouillon avec la formule et les parts
 *    demandées, depuis la distribution de la demande, avec le point de retrait et les absences à venir
 *    de l'ancienne, qui reste signée ; la demande ne reçoit qu'une réponse, et l'adhérent n'en pose
 *    pas d'autre tant que le brouillon attend sa signature ;
 * 8. le producteur refuse avec un mot, que l'e-mail porte, et ne refuse pas sans ;
 * 8 bis. la fiche de l'adhérent dit le dernier refus, d'un changement comme d'un arrêt, avec sa date
 *    et le mot du producteur, jusqu'à la demande suivante (P10, G11-14) ;
 * 9. seul le producteur répond, ni l'adhérent ni le collectif ;
 * 10. une demande qui attend encore quand la vente de sa distribution naît glisse à la suivante, et
 *    l'accord part de celle-ci (H3) ;
 * 11. l'accueil AMAP du producteur porte la demande, avec ses deux gestes, et sa carte la compte ;
 * 11 bis. le tableau de bord du bureau porte les changements de formule qui attendent ses
 *    producteurs, chacun menant à la souscription ouverte depuis la fiche de l'adhérent, et le bloc
 *    disparaît quand aucun n'attend (amap-oeil-neuf, lot demandes) ;
 * 12. le brouillon qu'ouvre l'accord se signe par le chemin du changement, que la route ordinaire
 *    emprunte ; l'adhérent ne le voit pas dans ses contrats, mais la carte de l'accord, sur sa fiche
 *    et sur son accueil, mène au panneau de signature, et la fiche de l'ancienne mène ensuite à la
 *    nouvelle ;
 * 13. la signature clôt l'ancienne souscription la veille de la première distribution ouverte, la
 *    nouvelle en part, les absences d'après la bascule suivent l'adhérent, qui ne prend qu'une place,
 *    et les ventes que l'ancienne quitte se jugent sous leur verrou ;
 * 14. après la bascule, l'ancienne souscription se lit terminée dans « Mes contrats », sur l'accueil
 *    et dans la liste du bureau ;
 * 15. une absence d'avant la bascule reportée après elle est servie par l'ancienne, à son prix ;
 * 16. la signature ne pose aucune échéance, ni sur l'ancienne souscription ni sur la nouvelle, et
 *    n'écrit aucune ligne sur la cagnotte déjà ouverte ;
 * 17. une formule moins chère se signe sans aucun choix d'excédent, ni pour le titulaire ni pour le
 *    producteur ;
 * 18. le délai de souscription du contrat ne ferme pas la signature du brouillon d'un accord ;
 * 19. la signature d'un changement en cagnotte ouvre la cagnotte de l'adhérent chez le producteur
 *    quand elle est fermée, comme toute signature (CAG-01) ;
 * 20. entre la signature et la fin de l'ancienne souscription, l'accueil compte le contrat une fois
 *    (O1) ;
 * 21. le brouillon d'un changement qui ne peut plus commencer ne se signe plus, et ni la carte ni
 *    l'en-tête n'en offrent la porte ;
 * 22. un changement signé avant le début de l'ancienne souscription la résilie sans dates, et la
 *    nouvelle prend toute la saison ;
 * 23. un changement recopie les dates de l'ancienne souscription telles quelles, sans que le minimum
 *    ni le maximum du contrat les repèsent (G10-01, voie b) ;
 * 24. une résiliation de l'ancienne souscription posée entre l'accord et la signature l'emporte
 *    (décision du 17/11) : par le producteur ou par le bureau, elle retire le brouillon et l'accord,
 *    l'adhérent peut souscrire de nouveau au contrat, et une signature préparée avant elle est
 *    refusée sans rien écrire ; la suppression d'un brouillon de
 *    changement retire aussi son accord, sans qu'un refus plus ancien redevienne le dernier ;
 * 25. la signature attend le verrou de l'AMAP, et relit sous lui la première distribution de la
 *    nouvelle formule, qu'une annulation par le bureau a pu retirer ;
 * 26. après la bascule, une résiliation ne prolonge pas l'ancienne souscription : le panneau ne
 *    propose que les dates jusqu'à sa fin, et une fin plus tardive est refusée ;
 * 27. une formule à prix négatif ne s'offre pas au changement, et sa demande se refuse dès l'envoi ;
 * 28. « Résilier », sur la nouvelle souscription, dit ce que l'ancienne laisse à régler ou a réglé en
 *    trop, et la résiliation écrit le reste dû qu'il annonce ;
 * 29. l'échéance réglée sur l'ancienne souscription au-delà de ses paniers paie ceux de la nouvelle,
 *    et n'est en trop qu'au-delà de ce que les deux doivent ensemble ;
 * 30. la nouvelle souscription garde le mode de règlement de l'ancienne, et un chèque reçu sur
 *    l'ancienne interdit à la nouvelle un mode sans échéances : la dérogation du brouillon se refuse,
 *    et sa signature aussi quand le chèque arrive après la dérogation ;
 * 31. une souscription résiliée pendant que son changement attend ne se change plus : ni la fiche du
 *    producteur ni celle de l'adhérent ne portent encore la demande, et l'accord envoyé d'une page restée
 *    ouverte est refusé sans ouvrir de brouillon ;
 * 32. le montant du contrat ne fait pas la somme des échéances quand l'ancienne souscription laisse un
 *    dû ou un trop réglé : les deux fiches et « Changer de règlement » le disent sur leur propre ligne ;
 * 33. l'ancienne souscription, restée signée, ne se reconduit pas : l'adhérente est invitée une fois, avec sa nouvelle
 *    formule, le contrat terminé et le tableau de bord la comptent une fois, et un changement signé puis résilié ne laisse
 *    rien à reconduire.
 *
 * Décor : `SubscriptionFixtureTest`, la souscription au nom d'un adhérent relié au compte salarié du
 * décor, qui n'a aucun autre droit sur l'AMAP ni sur le producteur.
 *
 * Lancement : dev/test package=amap file=SubscriptionRequest
 */
class SubscriptionRequestTest extends SubscriptionFixtureTest {

	public function init(): void {

		parent::init();

		$this->seedRace();

	}

	public function testTheMemberRequestsThenWithdraws(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$this->connect($this->userEmployee);

		// Le panneau s'ouvre aussi par son adresse, en page entière : la réponse mène à la fiche, qu'un
		// rechargement sur place ne ferait que rouvrir sur une demande que la porte refuse désormais.
		$this->assertEquals(
			SubscriptionUi::urlSubscription($this->amapOf($eSubscription), $eSubscription, success: 'amap\SubscriptionRequest::created'),
			$this->redirection('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]),
			'la demande ne ramène pas l\'adhérent sur sa fiche en disant qu\'elle est partie'
		);

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

		$this->assertTrue($eSubscriptionRequest->notEmpty(), 'la demande n\'attend pas');
		$this->assertEquals(
			[SubscriptionRequest::CHANGE, $eProductOther['id'], 1.0, $this->nth($cDistribution, 0)['id'], $this->userEmployee],
			[$eSubscriptionRequest['type'], $eSubscriptionRequest['product']['id'], (float)$eSubscriptionRequest['parts'], $eSubscriptionRequest['distribution']['id'], $eSubscriptionRequest['createdBy']['id']],
			'la demande ne porte pas la formule, les parts de la souscription, la prochaine distribution ou son auteur'
		);

		$this->assertEquals([\NotExpectedAction::class, 'acceptCreate'], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]), 'une seconde demande s\'ajoute à celle qui attend');

		$action = $this->executePageAction('amap/subscriptionRequest:doWithdraw', ['id' => $eSubscriptionRequest['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'le retrait est refusé');
		$this->assertEquals('SubscriptionRequest::withdrawn', $this->fqn($action), 'le retrait ne dit pas que la demande est retirée');
		$this->assertEquals(SubscriptionRequest::WITHDRAWN, $this->status($eSubscriptionRequest), 'la demande retirée attend encore');

		$this->assertEquals([\NotExpectedAction::class, 'acceptWithdraw'], $this->executePage('amap/subscriptionRequest:doWithdraw', ['id' => $eSubscriptionRequest['id']]), 'une demande retirée se retire une seconde fois');

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]), 'une demande retirée empêche d\'en envoyer une autre');

	}

	/**
	 * Deux envois simultanés passent tous les deux la porte de la page, lue avant toute écriture : le
	 * second se rejoue ici sur une demande préparée avant que le premier n'écrive, et c'est la relecture
	 * sous verrou de `SubscriptionRequestLib::create()` qui le refuse.
	 */
	public function testTwoSimultaneousRequestsLeaveOneWaiting(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$this->connect($this->userEmployee);

		$eSubscriptionRequestFirst = $this->prepared($eSubscription);
		$eSubscriptionRequestSecond = $this->prepared($eSubscription);

		foreach([$eSubscriptionRequestFirst, $eSubscriptionRequestSecond] as $eSubscriptionRequest) {
			$this->assertTrue($eSubscriptionRequest->acceptCreate(), 'témoin : la porte ne laisse pas passer les deux envois');
			$eSubscriptionRequest['product'] = $eProductOther;
		}

		$fw = new \FailWatch();

		SubscriptionRequestLib::create($eSubscriptionRequestFirst);

		$this->assertTrue($fw->ok(), 'le premier envoi est refusé');

		SubscriptionRequestLib::create($eSubscriptionRequestSecond);

		$this->assertTrue($fw->has('SubscriptionRequest::waiting'), 'le second envoi n\'est pas refusé pour la demande qui attend');

		$this->assertEquals(1, SubscriptionRequest::model()->whereSubscription($eSubscription)->whereStatus(SubscriptionRequest::WAITING)->count(), 'deux demandes attendent sur la souscription');

	}

	public function testTheRequestedFormulaIsAnotherOneOfTheContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription] = $this->changeScene();

		$this->connect($this->userEmployee);

		$this->assertEquals([\FailAction::class, 'SubscriptionRequest::product.offered'], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eSubscription['product']['id']]), 'la formule déjà prise se demande');
		$this->assertEquals([\FailAction::class, 'SubscriptionRequest::product.offered'], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $this->product(4.0)['id']]), 'un produit hors du contrat se demande');
		$this->assertEquals([\FailAction::class, 'SubscriptionRequest::product.offered'], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => '']), 'une demande sans formule part');

		$this->assertTrue(SubscriptionRequestLib::getWaitingBySubscription($eSubscription)->empty(), 'une demande refusée attend');

	}

	public function testOnlyTheHolderRequests(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$input = ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']];

		// Le bureau de l'AMAP, aussi désigné second adhérent : il lit la souscription par deux chemins,
		// et aucun ne lui ouvre la demande.
		$eSubscription['customerSecond'] = $this->customer($this->getStructure($this->amap), 'Bruno', $this->getUser(self::USER));
		SubscriptionLib::update($eSubscription, ['customerSecond']);

		foreach([self::USER => 'le bureau et second adhérent', $this->userProducer => 'le producteur'] as $user => $who) {

			$this->connect($user);

			$this->assertEquals([\NotAllowedAction::class, 'canCreate'], $this->executePage('amap/subscriptionRequest:doCreate', $input), $who.' demande à changer de formule');

		}

		$this->connect($this->userEmployee);
		$this->executePage('amap/subscriptionRequest:doCreate', $input);

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

		foreach([self::USER => 'le bureau et second adhérent', $this->userProducer => 'le producteur'] as $user => $who) {

			$this->connect($user);

			$this->assertEquals([\NotAllowedAction::class, 'canWrite'], $this->executePage('amap/subscriptionRequest:doWithdraw', ['id' => $eSubscriptionRequest['id']]), $who.' retire la demande du titulaire');

		}

		$this->assertEquals(SubscriptionRequest::WAITING, $this->status($eSubscriptionRequest), 'la demande n\'attend plus');

	}

	public function testTheDelayBoundsTheRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution] = $this->changeScene();

		$this->connect($this->userEmployee);

		$eSubscriptionRequest = $this->prepared($eSubscription);

		$this->assertEquals($this->getDeliveryDate($this->nth($cDistribution, 2)), $eSubscriptionRequest['changeDeadline'], 'le délai par défaut ne court pas jusqu\'à la troisième distribution');
		$this->assertTrue($eSubscriptionRequest->assertCreate(), 'témoin : la demande ne s\'ouvre pas dans le délai');

		$this->tune($eContract, ['changeDelay' => 1]);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 0)).' 12:00:00');
		$this->assertTrue($this->prepared($eSubscription)->assertCreate(), 'la demande se ferme le jour même de la dernière distribution du délai');

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 12:00:00');
		$this->assertFalse($this->prepared($eSubscription)->assertCreate(), 'la demande s\'ouvre après le délai du contrat');

		$this->setClock($this->day(0).' 12:00:00');

		$this->tune($eContract, ['changeDelay' => NULL]);

		$eSubscriptionRequest = $this->prepared($eSubscription);

		$this->assertEquals(NULL, $eSubscriptionRequest['changeDeadline'], 'un contrat sans délai pose un dernier jour');
		$this->assertFalse($eSubscriptionRequest->assertCreate(), 'un contrat sans délai propose la demande');

	}

	public function testAnOrderByDateHasNoFormulaToChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene(3);

		$this->orderByDate($eStructureAmap, $eContract);

		$eCustomer = $this->customer($eStructureAmap, 'Élise', $this->getUser($this->userEmployee));

		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, $this->gridNumbers($eContract, $cDistribution));

		$this->connect($this->userEmployee);

		$this->assertEquals(
			[\NotExpectedAction::class, 'acceptCreate'],
			$this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => '']),
			'une commande par date demande à changer de formule'
		);

	}

	public function testTheMemberPageSaysTheRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$this->connect($this->userEmployee);

		$button = SubscriptionRequestUi::urlCreate($eSubscription).'"';
		$withdraw = 'subscriptionRequest:doWithdraw';

		$gestures = $this->memberPageHeader($eSubscription);

		$this->assertTrue(str_contains($gestures, $button), 'la fiche du titulaire n\'ouvre pas la demande');
		$this->assertEquals([
			['Inviter un second adhérent', 'Demander à changer de produit', 'Mon engagement en PDF', 'Demander à arrêter ma souscription'],
			[]
		], $this->recordDiscs($gestures), 'les gestes du titulaire ne sont plus en disques à côté de sa fiche');
		$this->assertFalse(str_contains($gestures, 'dropdown-list'), 'la fiche du titulaire garde une roue');

		$panel = new SubscriptionRequestUi()->create($this->prepared($eSubscription));

		$this->assertTrue(str_contains($panel->body, 'value="'.$eProductOther['id'].'"'), 'le panneau ne propose pas l\'autre formule');
		$this->assertFalse(str_contains($panel->body, 'value="'.$eSubscription['product']['id'].'"'), 'le panneau propose la formule déjà prise');

		$this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id']]);

		$html = $this->memberRequest($eSubscription);
		[, $eSubscriptionRequestStop] = $this->memberRequests(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));

		$this->assertFalse(str_contains($this->memberPageHeader($eSubscription), $button), 'la fiche propose une seconde demande');
		$this->assertEquals($eProductOther['id'], $eSubscriptionRequestStop['eSubscriptionRequestWaiting']['product']['id'], 'la fiche du titulaire ne porte pas la demande en attente');
		$this->assertTrue(str_contains($html, $withdraw), 'le titulaire ne retire pas sa demande');

		$eSubscription['customerSecond'] = $this->customer($this->getStructure($this->amap), 'Bruno', $this->getUser($this->userProducer));
		SubscriptionLib::update($eSubscription, ['customerSecond']);

		$this->connect($this->userProducer);

		$html = $this->memberRequest($eSubscription);
		[, $eSubscriptionRequestStop] = $this->memberRequests(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));

		$this->assertEquals($eProductOther['id'], $eSubscriptionRequestStop['eSubscriptionRequestWaiting']['product']['id'], 'la fiche du second adhérent ne porte pas la demande en attente');
		$this->assertFalse(str_contains($html, $withdraw), 'le second adhérent retire la demande du titulaire');

	}

	public function testTheSignPanelRendersWithOrWithoutTheDelay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(3);

		$eSubscription = $this->subscribe($eStructureAmap, $eContract, $this->post($eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution->getIds()));

		$this->assertTrue($this->signPanel($eSubscription) !== '', 'le panneau de signature ne se rend pas sous un délai de changement');

		$this->tune($eContract, ['changeDelay' => NULL]);

		$this->assertTrue($this->signPanel($eSubscription) !== '', 'le panneau de signature ne se rend pas sans délai de changement');

	}

	/**
	 * Le rang que le panneau de signature et la dernière marche du contrat nomment : le délai du
	 * contrat, ramené au nombre de dates de la souscription, tel quel sans aucune date, et rien sans
	 * délai. Le rang de la demande (`changeDeadline`) se lit à la même règle.
	 */
	public function testTheChangeRankIsBoundedByTheDistributions(): void {

		$eContract = new Contract(['changeDelay' => 3]);

		$this->assertEquals(2, SubscriptionRequestLib::getChangeRank($eContract, 2), 'un délai de trois sur deux dates vise une troisième distribution qui n\'existe pas');
		$this->assertEquals(3, SubscriptionRequestLib::getChangeRank($eContract, 5), 'un délai de trois sur cinq dates ne vise plus la troisième');
		$this->assertEquals(3, SubscriptionRequestLib::getChangeRank($eContract, 0), 'sans aucune date, le rang n\'est plus celui que le contrat annonce');
		$this->assertEquals(NULL, SubscriptionRequestLib::getChangeRank(new Contract(['changeDelay' => NULL]), 5), 'un contrat sans délai rend un rang');

	}

	/**
	 * Un contrat réglé par chèques sur quatre mois qui se suivent, une seconde formule à
	 * 10,00 € la distribution, et la souscription signée par le producteur au nom d'un adhérent relié
	 * au compte salarié.
	 */
	public function testTheProducerAccepts(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$eDistributionAbsent = $this->nth($cDistribution, 3);
		$eSubscriptionDistributionAbsent = SubscriptionDistribution::model()
			->select(['id'])
			->whereSubscription($eSubscription)
			->whereDistribution($eDistributionAbsent)
			->get();

		$eSubscriptionDistributionAbsent['status'] = SubscriptionDistribution::ABSENT;

		// Sans `absent()` ni `build()` : le décor veut une absence posée, pas le compte des absences
		// permises ni le déplacement des ventes, que ce test ne juge pas.
		SubscriptionDistributionLib::update($eSubscriptionDistributionAbsent, ['status']);

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'l\'accord est refusé');
		$this->assertEquals('SubscriptionRequest::accepted', $this->fqn($action), 'l\'accord ne dit pas ce qu\'il fait');

		$eSubscriptionRequest = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());

		$this->assertEquals([SubscriptionRequest::ACCEPTED, $this->userProducer, $this->nth($cDistribution, 0)['id']], [$eSubscriptionRequest['status'], $eSubscriptionRequest['answeredBy']['id'], $eSubscriptionRequest['distribution']['id']], 'la demande n\'est pas acceptée par le producteur depuis sa distribution');
		$this->assertTrue($eSubscriptionRequest['subscriptionNew']->notEmpty(), 'la demande acceptée ne désigne pas la nouvelle souscription');

		$eSubscriptionNew = SubscriptionLib::getById($eSubscriptionRequest['subscriptionNew']['id'], Subscription::getSelection());

		$this->assertEquals(
			[Subscription::DRAFT, $eProductOther['id'], (float)$eSubscription['parts'], $eSubscription['customer']['id'], $eSubscription['shopPoint']['id'], $this->nth($cDistribution, 0)['shopDate']['deliveryDate'], $eSubscription['endAt']],
			[$eSubscriptionNew['status'], $eSubscriptionNew['product']['id'], (float)$eSubscriptionNew['parts'], $eSubscriptionNew['customer']['id'], $eSubscriptionNew['shopPoint']['id'], $eSubscriptionNew['startAt'], $eSubscriptionNew['endAt']],
			'la nouvelle souscription n\'est pas un brouillon de la formule et des parts demandées, au nom de l\'adhérent, à son point de retrait, depuis la distribution de la demande'
		);

		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscription['id'], ['status'])['status'], 'l\'ancienne souscription ne court plus jusqu\'à la signature de la nouvelle');

		$statuses = [];

		foreach(SubscriptionDistribution::model()->select(['distribution', 'status'])->whereSubscription($eSubscriptionNew)->getCollection() as $eSubscriptionDistributionNew) {
			$statuses[$eSubscriptionDistributionNew['distribution']['id']] = $eSubscriptionDistributionNew['status'];
		}

		$this->assertEquals($cDistribution->count(), count($statuses), 'la nouvelle souscription ne reprend pas toutes les dates de l\'ancienne à partir de la distribution');
		$this->assertEquals(SubscriptionDistribution::ABSENT, $statuses[$eDistributionAbsent['id']], 'l\'absence à venir ne suit pas l\'adhérent');

		$this->assertEquals([\NotExpectedAction::class, 'acceptAccept'], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'une demande acceptée s\'accepte une seconde fois');
		// Le refus d'une page restée ouverte : la route laisse passer, la demande relue sous verrou rend l'alerte.
		$this->assertEquals([\FailAction::class, 'SubscriptionRequest::answered'], $this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequest['id'], 'refusedReason' => 'Trop tard']), 'une demande acceptée se refuse ensuite, ou sans l\'alerte');
		$this->assertEquals(
			[SubscriptionRequest::ACCEPTED, NULL],
			array_values(SubscriptionRequestLib::getById($eSubscriptionRequest['id'], ['status', 'refusedReason'])->extracts(['status', 'refusedReason'])),
			'le refus d\'une demande acceptée a écrit'
		);

		$this->connect($this->userEmployee);

		$this->assertFalse($this->prepared($eSubscription)->acceptCreate(), 'l\'adhérent pose une autre demande pendant que la nouvelle souscription attend sa signature');

		[$eSubscriptionRequestChange] = $this->memberRequests(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));

		$this->assertEquals($eSubscriptionRequest['id'], $eSubscriptionRequestChange['eSubscriptionRequestAccepted']['id'], 'la fiche de l\'adhérent ne porte pas l\'accord');

		$mail = implode(' ', MailUi::getSubscriptionRequestAcceptedMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)));

		$this->assertTrue(str_contains($mail, encode($eProductOther['name'])), 'l\'e-mail d\'accord ne nomme pas la nouvelle formule');

	}

	/**
	 * Le brouillon qu'ouvre l'accord se signe par le seul chemin qui clôt l'ancienne souscription, que
	 * la route ordinaire emprunte (`SubscriptionLib::sign()`). Tant qu'il attend, l'adhérent ne le
	 * voit pas dans ses contrats, mais la carte de l'accord, sur sa fiche et sur son accueil, mène au
	 * panneau de signature ; le second adhérent la lit sans la porte. Une fois signé, la fiche de
	 * l'ancienne mène à la nouvelle.
	 */
	public function testTheAcceptedDraftSignsByTheChangePath(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userEmployee);

		$cSubscriptionMine = SubscriptionLib::getByAmapAndCustomer($this->getStructure($this->amap), $eSubscription['customer']);

		$this->assertTrue($cSubscriptionMine->offsetExists($eSubscription['id']), 'témoin : la souscription de l\'adhérent n\'est pas dans ses contrats');
		$this->assertFalse($cSubscriptionMine->offsetExists($eSubscriptionNew['id']), 'le brouillon de l\'accord paraît dans les contrats de l\'adhérent');

		$card = $this->memberRequest($eSubscription);

		$this->assertTrue(str_contains($card, SubscriptionUi::urlSign($eSubscriptionNew)), 'la carte de l\'accord ne mène pas au panneau de signature');

		$home = $this->viewData('amap/'.$this->amap);

		$this->assertEquals([$eSubscription['id']], $home->cSubscriptionRequestAccepted->getKeys(), 'l\'accueil de l\'adhérent ne porte pas l\'accord qui attend sa signature');

		$panel = $this->signPanel($eSubscriptionNew);

		$this->assertFalse(str_contains($panel, 'name="paymentChecks"'), 'le panneau de signature du brouillon fait choisir le nombre de chèques');

		$action = $this->executePageAction('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent());

		$this->assertEquals(\ReloadAction::class, get_class($action), 'la signature du brouillon de l\'accord est refusée');
		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscriptionNew['id'], ['status'])['status'], 'le brouillon de l\'accord n\'est pas signé');

		$html = $this->memberRequest($eSubscription);

		$this->assertTrue(str_contains($html, SubscriptionUi::urlSubscription($this->getStructure($this->amap), $eSubscriptionNew)), 'la fiche de l\'ancienne souscription ne mène pas à la nouvelle');

		$this->connect($this->userProducer);

		$data = $this->viewData('ferme/'.$this->structureFirst.'/amap/'.$eSubscription['contract']['producer']['id'].'/souscriptions/'.$eSubscription['id']);

		$this->assertEquals($eSubscriptionNew['id'], $data->eSubscriptionRequestReplaced['subscriptionNew']['id'], 'la fiche du producteur ne sait pas quelle souscription remplace l\'ancienne');
		$this->assertTrue(str_contains(new SubscriptionRequestUi()->getReplaced($data->eSubscriptionRequestReplaced, SubscriptionUi::url($data->eStructure, $data->eSubscriptionRequestReplaced['subscriptionNew'])), SubscriptionUi::url($data->eStructure, $eSubscriptionNew)), 'la fiche du producteur ne mène pas à la nouvelle souscription');

	}

	/**
	 * La signature clôt l'ancienne souscription la veille de la première distribution de la nouvelle
	 * formule, relue au jour de la signature : les dates de part et d'autre, la demande qui désigne
	 * cette distribution, les absences d'après la bascule qui suivent l'adhérent, et une seule place
	 * prise.
	 */
	public function testTheSignatureClosesTheOldSubscription(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, $eSubscriptionRequest, $eSubscriptionNew] = $this->switchScene();

		$eDistributionFirst = $this->nth($cDistribution, 3);
		$dateFirst = $eDistributionFirst['shopDate']['deliveryDate'];
		$endAt = new \DateTimeImmutable($dateFirst)->modify('-1 day')->format('Y-m-d');

		$this->assertEquals(1, SubscriptionLib::countPlacesTaken($eContract), 'témoin : le contrat ne compte pas une place avant la signature');

		$this->signNew($eSubscriptionNew);

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt']);
		$eSubscriptionNewRead = SubscriptionLib::getById($eSubscriptionNew['id'], ['status', 'startAt']);

		$this->assertEquals([Subscription::SIGNED, $endAt], [$eSubscriptionRead['status'], $eSubscriptionRead['endAt']], 'l\'ancienne souscription ne finit pas, signée, la veille de la nouvelle formule');
		$this->assertEquals([Subscription::SIGNED, $dateFirst], [$eSubscriptionNewRead['status'], $eSubscriptionNewRead['startAt']], 'la nouvelle souscription ne part pas, signée, de la première distribution ouverte');
		$this->assertEquals($eDistributionFirst['id'], SubscriptionRequestLib::getById($eSubscriptionRequest['id'], ['distribution'])['distribution']['id'], 'la demande ne désigne pas la distribution d\'où part la nouvelle formule');

		$this->assertEquals($this->datesOf($cDistribution, 0, 2), $this->datesBySubscription($eSubscription), 'l\'ancienne souscription garde des dates après la bascule, ou en perd avant');
		$this->assertEquals($this->datesOf($cDistribution, 3, $cDistribution->count() - 1), $this->datesBySubscription($eSubscriptionNew), 'la nouvelle souscription porte des dates d\'avant la bascule, ou en perd après');

		$this->assertEquals(SubscriptionDistribution::ABSENT, $this->statusAt($eSubscriptionNew, $this->nth($cDistribution, 8)), 'l\'absence d\'après la bascule ne suit pas l\'adhérent');

		$this->assertEquals(1, SubscriptionLib::countPlacesTaken($eContract), 'l\'adhérent prend deux places après la signature');

		// L'ancienne finit la veille de la première distribution ouverte : elle n'en garde aucune d'où
		// partirait une autre demande.
		$this->assertTrue($this->prepared($eSubscription)['eDistributionFirst']->empty(), 'l\'ancienne souscription, remplacée, garde une distribution d\'où partir');
		$this->assertFalse($this->prepared($eSubscription)->acceptCreate(), 'l\'ancienne souscription, remplacée, accepte une nouvelle demande de changement');

	}

	/** Une facture du producteur validée pendant que l'adhérent signe laissait vider la vente facturée. */
	public function testTheSignatureJudgesTheSalesBehindTheirLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), $this->nth($cDistribution, 5));

		$this->assertSaleLockedBefore($eSubscription, $this->nth($cDistribution, 5), fn() => $this->signNew($eSubscriptionNew), Subscription::model(), 'le changement de formule signé');

		$this->assertTrue(SaleLib::getBySubscriptionAfterForUpdate($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 4)))->empty(), 'témoin : la vente d\'après la bascule garde le panier de l\'ancienne formule');

	}

	/**
	 * L'ancienne souscription reste signée après un changement de formule : la reconduction invitait l'adhérente deux
	 * fois, dont une avec son ancienne formule cochée d'avance, et le tableau de bord la comptait deux fois.
	 */
	public function testTheReplacedSubscriptionIsNotRenewed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene();

		$eStructureAmap = $this->amapOf($eSubscription);

		$figures = DashboardLib::getFigures($eStructureAmap, \Clock::date());

		$this->signNew($eSubscriptionNew);

		$this->assertEquals($figures, DashboardLib::getFigures($eStructureAmap, \Clock::date()), 'le tableau de bord compte deux souscriptions pour une');
		$this->assertEquals(0, SubscriptionLib::countBelowAbsencesMin($eContract, 1), 'l\'ancienne souscription, sans absence, refuse un minimum que la nouvelle tient');

		$eContractCopy = $this->continued($eContract, $eSubscription);

		$this->assertEquals(1, ContractLib::countContinuationCustomers($eContractCopy), 'témoin : la publication de la copie ne prévient pas l\'adhérente');

		$this->open($eContractCopy);

		$eContractCopy = ContractLib::getByProducerAndId($this->producer($eContract), $eContractCopy['id']);

		$this->assertEquals([$eSubscriptionNew['id']], SubscriptionLib::getRenewal($eContract, SubscriptionLib::getNewForRenewal($eContractCopy))->getIds(), 'la reconduction n\'invite pas l\'adhérente une fois, avec sa nouvelle formule');
		$this->assertEquals([$eSubscriptionNew['id']], SubscriptionLib::getContinuationsAwaitedByContract($eContractCopy, Contract::PRODUCER)->getIds(), 'le suivi de la reconduction n\'attend pas une seule réponse de l\'adhérente');

	}

	/** La carte du contrat terminé annonce le compte que la reconduction invitera. */
	public function testTheFinishedContractCountsTheMemberOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, , , , , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);
		$this->endSeason($eContract);

		$this->connect($this->userProducer);

		$data = $this->viewData('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats');

		$this->assertEquals(1, $data->cContractFinished[$eContract['id']]['subscriptionsRenewable'], 'le contrat terminé ne compte pas une fois l\'adhérente qui a changé de formule');

	}

	/** Le changement signé puis résilié ne laisse rien à reconduire : l'ancienne formule revenait à la place de la nouvelle. */
	public function testTheCanceledChangeIsNotContinued(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$eStructureAmap = $this->amapOf($eSubscription);
		$figures = DashboardLib::getFigures($eStructureAmap, \Clock::date());

		$this->signNew($eSubscriptionNew);
		$this->cancelAt($eSubscriptionNew, $this->nth($cDistribution, 5));

		$this->assertEquals($figures, DashboardLib::getFigures($eStructureAmap, \Clock::date()), 'la nouvelle formule résiliée en gardant des distributions ne compte plus l\'adhérente une fois');

		$eContractCopy = $this->continued($eContract, $eSubscription);

		$this->assertEquals(0, ContractLib::countContinuationCustomers($eContractCopy), 'la publication de la copie prévient l\'adhérente partie');

		$this->open($eContractCopy);

		$this->assertTrue(SubscriptionLib::getContinuations($eSubscription['customer'], SubscriptionLib::getSubscribableByAmap($this->amapOf($eSubscription)))->empty(), 'l\'accueil propose à l\'adhérente partie de reprendre son ancienne formule');

	}

	public function testAChangeCanceledBeforeItsFirstBasketStillCountsTheMember(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene();

		$eStructureAmap = $this->amapOf($eSubscription);
		$figures = DashboardLib::getFigures($eStructureAmap, \Clock::date());

		$this->signNew($eSubscriptionNew);

		$this->connect($this->userProducer);

		$eSubscriptionNew = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());

		SubscriptionLib::cancel($eSubscriptionNew, ['endAt' => $eSubscriptionNew->getEndAtEmpty(), 'canceledReason' => 'zzTest résiliation']);

		$this->assertEquals([], $this->datesBySubscription($eSubscriptionNew), 'témoin : la nouvelle formule résiliée garde des distributions');
		$this->assertTrue($this->datesBySubscription($eSubscription) !== [], 'témoin : l\'ancienne formule n\'a servi aucune distribution');
		$this->assertEquals($figures, DashboardLib::getFigures($eStructureAmap, \Clock::date()), 'l\'adhérente, dont la nouvelle formule n\'a rien servi, sort du compte de l\'AMAP');

	}

	/**
	 * Un changement signé avant le début de l'ancienne souscription ne lui laisse aucune veille où
	 * s'arrêter : elle est résiliée, sa fin reste sur son début, elle ne garde aucune date, et la
	 * nouvelle prend toute la saison (arbitrage du 11/10).
	 */
	public function testAChangeBeforeTheStartCancelsTheOldSubscription(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userEmployee);

		$dateFirst = $this->prepared($eSubscription)['eSubscriptionRequestAccepted']['eDistributionFirst']['shopDate']['deliveryDate'];
		$dates = $this->datesBySubscription($eSubscription);

		$this->assertEquals($eSubscription['startAt'], $dateFirst, 'témoin : l\'ancienne souscription a commencé avant la nouvelle formule');

		$this->signNew($eSubscriptionNew);

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());
		$eSubscriptionNewRead = SubscriptionLib::getById($eSubscriptionNew['id'], ['status', 'startAt']);

		$this->assertEquals([Subscription::CANCELED, $eSubscription['startAt']], [$eSubscriptionRead['status'], $eSubscriptionRead['endAt']], 'l\'ancienne souscription n\'est pas résiliée sur son début');
		$this->assertTrue($eSubscriptionRead['canceledAt'] !== NULL, 'l\'ancienne souscription résiliée ne dit pas quand');
		$this->assertEquals([], $this->datesBySubscription($eSubscription), 'l\'ancienne souscription résiliée avant son début garde des dates');

		$this->assertEquals([Subscription::SIGNED, $dateFirst], [$eSubscriptionNewRead['status'], $eSubscriptionNewRead['startAt']], 'la nouvelle souscription ne part pas, signée, du début de l\'ancienne');
		$this->assertEquals($dates, $this->datesBySubscription($eSubscriptionNew), 'la nouvelle souscription ne prend pas toute la saison de l\'ancienne');
		$this->assertEquals(1, SubscriptionLib::countPlacesTaken($eContract), 'l\'adhérent prend deux places, ou aucune, après la signature');

		// La souscription remplacée est résiliée sur un début encore à venir, mais la nouvelle tient déjà
		// sa place : elle n'est pas un arrêt qui retient la place libre.
		$this->assertTrue($eSubscriptionRead['endAt'] >= \Clock::date(), 'témoin : la borne de l\'ancienne souscription est passée');

		$this->tune($eContract, ['places' => 2]);

		$this->assertEquals(NULL, SubscriptionLib::getPlaceFreeFrom(ContractLib::getById($eContract['id'])), 'la souscription remplacée par un changement de formule retient la place libre jusqu\'à son début');

		$this->assertTrue(SubscriptionDistributionLib::getBySubscription($eSubscriptionRead)->empty(), 'la fiche de l\'ancienne souscription dit des distributions prises');

	}

	/**
	 * Après la bascule, l'ancienne souscription se lit terminée partout et jamais comme une seconde
	 * souscription en cours : l'onglet « Mes contrats », ce que l'accueil règle (accords, cagnottes)
	 * et la liste du bureau ne comptent que la nouvelle (T3, point 1).
	 */
	public function testTheOldSubscriptionReadsFinishedEverywhere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);

		$this->setClock($this->nth($cDistribution, 3)['shopDate']['deliveryDate'].' 08:00:00');

		$this->connect($this->userEmployee);

		$contracts = $this->viewData('amap/'.$this->amap);

		$this->assertEquals([$eSubscriptionNew['id']], $contracts->cSubscriptionRunning->getIds(), '« Mes contrats » ne range pas la seule nouvelle souscription parmi celles en cours');
		$this->assertEquals([$eSubscription['id']], $contracts->cSubscriptionOver->getIds(), '« Mes contrats » ne range pas l\'ancienne souscription parmi les terminées');

		$this->assertEquals([$eSubscriptionNew['id']], $contracts->cSubscriptionHome->getIds(), 'l\'accueil règle l\'ancienne souscription parmi celles en cours');
		$this->assertTrue($contracts->cSubscriptionRequestAccepted->empty(), 'l\'accueil porte encore l\'accord signé');

		$cSubscriptionBureau = SubscriptionLib::getRunningByAmapAndCustomers($this->getStructure($this->amap), new \Collection([$eSubscription['customer']['id'] => $eSubscription['customer']]));

		$this->assertEquals([$eSubscriptionNew['id']], $cSubscriptionBureau->getIds(), 'la liste du bureau compte l\'ancienne souscription parmi celles en cours');

	}

	/**
	 * Entre la signature et la fin de l'ancienne souscription, les deux courent sur le même contrat :
	 * ce que l'accueil règle (accords, cagnottes) compte le contrat une fois, par la nouvelle
	 * (arbitrage du 11/10, O1). L'onglet « Mes contrats » montre les deux cartes, l'ancienne
	 * jusqu'à sa dernière date.
	 */
	public function testTheHomeCountsTheContractOnceBeforeTheSwitch(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);

		$this->assertTrue(SubscriptionLib::isRunning(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())), 'témoin : l\'ancienne souscription ne court plus entre la signature et sa fin');

		$home = $this->viewData('amap/'.$this->amap);

		$this->assertEquals([$eSubscriptionNew['id']], $home->cSubscriptionHome->getIds(), 'l\'accueil règle deux fois le contrat entre la signature et la fin de l\'ancienne souscription');

	}

	/**
	 * Les deux cartes d'un changement de formule restent sous « En cours » jusqu'à la fin de
	 * l'ancienne souscription, et le compteur de la section dit un contrat (arbitrage du
	 * 18/10).
	 */
	public function testTheRunningCounterCountsTheContractOnceBeforeTheSwitch(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);

		$home = $this->viewData('amap/'.$this->amap.'/contrats');

		$subscriptions = $home->cSubscriptionRunning->getIds();
		sort($subscriptions);

		$this->assertEquals([$eSubscription['id'], $eSubscriptionNew['id']], $subscriptions, 'témoin : « En cours » ne montre pas l\'ancienne et la nouvelle souscription');
		$this->assertEquals(1, $home->contractsRunning, '« En cours » compte deux fois le contrat entre la signature et la fin de l\'ancienne souscription');

	}

	/**
	 * Le produit demandé quitte le contrat pendant l'attente : l'accord se refuserait, la carte n'en porte donc plus le
	 * bouton. Elle ne dit de le remettre au contrat que quand le producteur le peut, et l'accord passe une fois qu'il l'a fait.
	 */
	public function testAChangeToAProductTheContractLostIsHeld(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);
		$eContractProduct = ContractProduct::model()
			->select(['id', 'catalog'])
			->whereContract($eContract)
			->whereProduct($eProductOther)
			->get();

		$this->connect($this->userProducer);

		$this->assertEquals([['', TRUE], ['', TRUE]], $this->changeCards($eContract, $eSubscription), 'témoin : le produit encore au contrat, la demande ne propose pas de l\'accepter');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/contract:doDeleteProduct', ['id' => $eContractProduct['id']]), 'témoin : le produit demandé ne quitte pas le contrat');

		$text = 'Le contrat ne propose plus ce produit.';
		$textBack = $text.' Remettez-le au contrat pour accepter la demande.';

		$this->assertEquals([[$textBack, FALSE], [$textBack, FALSE]], $this->changeCards($eContract, $eSubscription), 'la demande propose un accord que le contrat refuse, ou ne dit pas comment le permettre');

		$action = $this->executePageAction('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]);

		$this->assertEquals(['SubscriptionRequest::product.withdrawn'], array_column($action->getFailWatch()->format(), 0), 'la demande d\'un produit que le contrat n\'a plus s\'accepte');

		$this->disable($eProductOther);
		$this->assertEquals([[$text, FALSE], [$text, FALSE]], $this->changeCards($eContract, $eSubscription), 'la carte dit de remettre au contrat un produit désactivé, que la recherche ne propose pas');
		$this->disable($eProductOther, \product\Product::ACTIVE);

		$this->tune($eContract, ['status' => Contract::ARCHIVED]);
		$this->assertEquals([$text, FALSE], $this->changeCards($eContract, $eSubscription)[0], 'la carte dit de remettre un produit à un contrat archivé');
		$this->tune($eContract, ['status' => Contract::OPEN]);

		$this->connect($this->userEmployee);
		$this->assertEquals([$text, FALSE], $this->changeCard(new SubscriptionRequestUi()->getProducer(SubscriptionRequestLib::getWaitingByProducer($this->producer($eContract)))), 'la carte dit de remettre le produit à qui ne gère pas le producteur');
		$this->connect($this->userProducer);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/contract:doCreateProduct', ['id' => $eContract['id'], 'product' => $eProductOther['id'], 'catalog' => $eContractProduct['catalog']['id'], 'number' => '1']), 'le produit retiré ne se remet pas au contrat');
		$this->assertEquals([['', TRUE], ['', TRUE]], $this->changeCards($eContract, $eSubscription), 'le produit remis au contrat, la demande ne propose pas de l\'accepter');
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'le produit remis au contrat, la demande ne s\'accepte pas');

	}

	/** Resté au contrat, le produit sans prix n'est pas à y remettre. */
	public function testAChangeToAProductWithoutPriceIsHeld(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$this->requested($eSubscription, $eProductOther);

		\catalog\Offer::model()->whereProduct($eProductOther)->delete();
		$this->inStructure($eProductOther['structure'], fn() => \product\Product::model()->whereId($eProductOther)->update(['privatePrice' => NULL]));

		$this->connect($this->userProducer);

		$card = ['Le contrat ne propose plus ce produit.', FALSE];

		$this->assertEquals([$card, $card], $this->changeCards($eContract, $eSubscription), 'la demande d\'un produit sans prix propose de l\'accepter, ou dit de le remettre au contrat');

	}

	/** Le geste que la carte propose permet l'accord : la dernière distribution passée, réactiver le produit n'y changerait rien. */
	public function testAChangeThatCannotStartDoesNotAskForTheProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$this->requested($eSubscription, $eProductOther);
		$this->disable($eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals(['Ce produit est désactivé. Réactivez-le pour accepter la demande.', FALSE], $this->changeCards($eContract, $eSubscription)[0], 'témoin : la carte ne dit pas de réactiver le produit');

		$this->setClock($cDistribution->last()['shopDate']['deliveryDate'].' 20:00:00');

		$this->assertEquals(['La dernière distribution de cette souscription est passée.', FALSE], $this->changeCards($eContract, $eSubscription)[0], 'la carte dit de réactiver un produit qui ne se livrera plus');

	}

	/** Le produit encore en vente, la carte proposait un accord toujours refusé : seul le refus y reste. */
	public function testAChangeThatCannotStartOnlyOffersItsRefusal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals([['', TRUE], ['', TRUE]], $this->changeCards($eContract, $eSubscription), 'témoin : la carte ne propose pas l\'accord tant qu\'une distribution reste');

		$this->setClock($cDistribution->last()['shopDate']['deliveryDate'].' 20:00:00');

		$cards = $this->changeCards($eContract, $eSubscription);

		$this->assertEquals(array_fill(0, 2, ['La dernière distribution de cette souscription est passée.', FALSE]), $cards, 'la carte propose un accord que plus aucune distribution ne permet');
		$this->assertTrue(str_contains($this->producerPage($eSubscription), SubscriptionRequestUi::urlRefuse($eSubscriptionRequest, 'subscription')), 'la carte ne propose plus de refuser');

	}

	/** La saison qui finit l'année suivante se lisait « du 15/11 au 15/02 » sur la carte du producteur. */
	public function testThePeriodOfAChangeSaysTheYearItEnds(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$this->requested($eSubscription, $eProductOther);

		$date = $this->getDeliveryDate($cDistribution->last());

		$this->connect($this->userProducer);

		$period = fn(): string => preg_match('#du [\d/]+ au ([\d/]+)#', $this->flatten($this->producerPage($eSubscription)), $match) ? $match[1] : '';

		foreach([substr($date, 0, 4) => \util\DateUi::DAY_MONTH, (int)substr($date, 0, 4) - 1 => \util\DateUi::DATE] as $year => $format) {
			$this->setClock($year.'-01-01 08:00:00');
			$this->assertEquals(\util\DateUi::numeric($date, $format), $period(), 'la période du changement, lue en '.$year.', se date mal');
		}

	}

	/** Le panier du dernier rang, avancé avant le départ de la demande, reste dû : la carte et le panneau de l'arrêt finissaient sur sa date. */
	public function testTheLastDateOfARequestIsTheLastBasketItTakes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$line = fn(int $rank): SubscriptionDistribution => SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($this->nth($cDistribution, $rank))
			->get();

		$last = function() use($eSubscription, $eProductOther, $cDistribution): array {

			$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

			return [
				$this->ranksLast(SubscriptionRequestLib::getNewStop($eSubscriptionRead), $cDistribution),
				$this->ranksLast($this->waiting($eSubscription), $cDistribution)
			];

		};

		$this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals([19, 19], $last(), 'témoin : la dernière distribution de la demande n\'est pas celle de la souscription');

		SubscriptionDistributionLib::absent($line(19), ['postponedTo' => (string)$this->nth($cDistribution, 1)['id']]);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		$this->assertEquals([18, 18], $last(), 'la demande finit sur la date d\'un panier avancé, qui reste dû');

	}

	/**
	 * Le brouillon d'un changement qui ne peut plus commencer ne se signe plus : la route le refuse, et
	 * ni la carte de l'accord ni l'en-tête de la fiche du brouillon n'en offrent la porte. Une formule
	 * que le contrat ne propose plus ferme la signature de la même façon.
	 */
	public function testAChangeDraftThatCannotStartClosesItsSignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userEmployee);

		$eStructureAmap = $this->getStructure($this->amap);

		$eSubscriptionNewRead = $this->changeDraft($eSubscriptionNew);

		$this->assertTrue($eSubscriptionNewRead->acceptSign(), 'témoin : le brouillon de l\'accord ne se signe pas');
		$this->assertTrue(str_contains($this->memberRequest($eSubscription), SubscriptionUi::urlSign($eSubscriptionNew)), 'témoin : la carte de l\'accord ne mène pas au panneau de signature');

		$this->setClock($cDistribution->last()['shopDate']['deliveryDate'].' 20:00:00');

		$eSubscriptionNewRead = $this->changeDraft($eSubscriptionNew);

		$this->assertFalse($eSubscriptionNewRead->acceptSign(), 'le brouillon d\'un changement qui ne peut plus commencer se signe encore');
		$this->assertFalse(str_contains($this->memberHeader($eStructureAmap, $eSubscriptionNewRead), SubscriptionUi::urlSign($eSubscriptionNew)), 'l\'en-tête du brouillon offre une signature que la route refuse');
		$this->assertFalse(str_contains($this->memberRequest($eSubscription), SubscriptionUi::urlSign($eSubscriptionNew)), 'la carte de l\'accord mène à une signature que la route refuse');

		$this->connect($this->userProducer);

		$eStructureProducer = $eSubscriptionNewRead['contract']['producer']['producer'];
		$producer = $this->renderView(ltrim(SubscriptionUi::url($eStructureProducer, $eSubscriptionNewRead), '/'), 'amap/subscription', '/ferme/{id}/amap/{amap}/souscriptions/{subscription@int}');

		$this->assertTrue(str_contains($producer, encode($eSubscriptionNewRead['contract']['name'])), 'témoin : la fiche du producteur ne se rend pas');
		$this->assertFalse(str_contains($producer, SubscriptionUi::urlSign($eSubscriptionNew)), 'l\'en-tête du producteur offre une signature que la route refuse');

		$this->connect($this->userEmployee);
		$this->assertEquals([\NotExpectedAction::class, 'closure'], $this->executePage('amap/subscription:sign', ['id' => $eSubscriptionNew['id']], 'GET'), 'la route ouvre le panneau de signature d\'un changement qui ne peut plus commencer');

		$eSubscriptionRequestWithdrawn = new SubscriptionRequest(['subscription' => new Subscription(['status' => Subscription::SIGNED]), 'eDistributionFirst' => $this->nth($cDistribution, 3), 'change' => []]);

		$this->assertFalse($eSubscriptionRequestWithdrawn->acceptSign(), 'une formule que le contrat ne propose plus se signe encore');

	}

	/**
	 * Une absence d'avant la bascule, reportée après elle, reste sur l'ancienne souscription, qui la
	 * sert à la date d'accueil à son prix : sa saison a payé ce panier (T3, point 3).
	 */
	public function testAPostponedAbsenceKeepsTheOldPrice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);

		$eDistributionHost = $this->nth($cDistribution, 6);

		$unitPrices = [];

		foreach($this->engaged($this->producer($eContract), $eDistributionHost) as $eSubscriptionDistribution) {
			$unitPrices[$eSubscriptionDistribution['subscription']['id']] = (float)$eSubscriptionDistribution['subscription']['unitPrice'];
		}

		ksort($unitPrices);

		$this->assertEquals(
			[$eSubscription['id'] => (float)$eSubscription['unitPrice'], $eSubscriptionNew['id'] => (float)SubscriptionLib::getById($eSubscriptionNew['id'], ['unitPrice'])['unitPrice']],
			$unitPrices,
			'la date d\'accueil ne sert pas le report par l\'ancienne souscription à son prix, et le panier de la nouvelle à côté'
		);

	}

	/**
	 * Le producteur résilie sur son début l'ancienne souscription, qui n'a pas encore commencé, après
	 * l'accord : la résiliation l'emporte et retire le brouillon avec l'accord (décision du 17/11), en
	 * gardant sa date, sa fin et son état.
	 */
	public function testACancelBeforeTheStartRemovesTheDraft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene(schedule: TRUE);

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->setClock(\Clock::date().' 09:00:00');

		$this->cancelAt($eSubscription, $this->nth($cDistribution, 0));

		// Le second geste d'une double résiliation n'écrit rien, et ne retire donc rien de plus.
		$this->cancelAt($eSubscription, $this->nth($cDistribution, 0));

		$eSubscriptionCanceled = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt']);

		$this->assertEquals([Subscription::CANCELED, $eSubscription['startAt']], [$eSubscriptionCanceled['status'], $eSubscriptionCanceled['endAt']], 'l\'ancienne souscription n\'est pas résiliée sur son début');

		$this->assertRemoved($eContract, $eSubscription, $eSubscriptionNew, $cDistribution);

	}

	/**
	 * Une résiliation posée après l'accord, au sixième jeudi, plus tard que la veille de la nouvelle
	 * formule : le brouillon et l'accord partent comme sur une résiliation avant le début, et rien ne
	 * bascule sur la nouvelle. C'était l'écart de F15, où le panneau annonçait 72 € et la signature en
	 * écrivait 108 sur la nouvelle.
	 */
	public function testALaterCancelRemovesTheDraft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$this->cancelAt($eSubscription, $this->nth($cDistribution, 5));

		$eSubscriptionCanceled = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt']);

		$this->assertEquals([Subscription::CANCELED, $this->nth($cDistribution, 5)['shopDate']['deliveryDate']], [$eSubscriptionCanceled['status'], $eSubscriptionCanceled['endAt']], 'l\'ancienne souscription n\'est pas résiliée au sixième jeudi');

		$this->assertRemoved($eContract, $eSubscription, $eSubscriptionNew, $cDistribution);

	}

	/** Une dérogation de l'ancienne souscription passe au brouillon qu'ouvre l'accord. */
	public function testAChangeKeepsTheModeOfTheSubscription(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->updateMode($eSubscription, Contract::SALE), 'témoin : la dérogation de l\'ancienne souscription est refusée');

		$eSubscriptionNew = $this->accepted(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $eProductOther);

		$this->assertEquals([Contract::WALLET, Contract::SALE], [$eSubscriptionNew['contract']['paymentMode'], $eSubscriptionNew['paymentMode']], 'le changement de formule perd le mode de règlement de la souscription');

	}

	/**
	 * Le chèque reçu sur l'ancienne souscription passe à la nouvelle à la signature, qui le supprimerait
	 * sous un mode sans échéances (`SubscriptionPaymentLib::moveMarkedBySubscription()`).
	 */
	public function testAReceivedCheckHoldsTheModeOfAChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$payment = SubscriptionPayment::model()->whereSubscription($eSubscription)->whereDueAt($this->getDeliveryDate($this->nth($cDistribution, 6)))->getValue('id');

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->updateMode($eSubscriptionNew, Contract::WALLET), 'témoin : la dérogation du brouillon est refusée sans chèque reçu');

		SubscriptionPaymentLib::receiveChecks(new \Collection([SubscriptionPaymentLib::getForPay($payment)]));

		$this->connect($this->userEmployee);

		$this->assertEquals(
			[\FailAction::class, 'SubscriptionRequest::subscription.checkReceived'],
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()),
			'la signature passe en cagnotte une souscription dont le producteur tient un chèque'
		);
		$this->assertEquals([Subscription::SIGNED, Subscription::DRAFT], [$this->statusOf($eSubscription), $this->statusOf($eSubscriptionNew)], 'la signature refusée a changé une souscription');
		$this->assertEquals([$eSubscription['id'], TRUE], $this->checkOf($payment), 'la signature refusée a perdu le chèque reçu');

		$message = $this->signMessage($eSubscriptionNew);

		$this->connect($this->userProducer);

		$messageProducer = $this->signMessage($eSubscriptionNew);

		$this->assertTrue(($message !== '' and $messageProducer !== '' and $message !== $messageProducer), 'le producteur lit de lui-même ce que lit l\'adhérent');

		$this->assertEquals([\ReloadAction::class, NULL], $this->updateMode($eSubscriptionNew, NULL), 'le brouillon ne revient pas au mode du contrat, qui garde le chèque');
		$this->assertEquals([\FailAction::class, 'Subscription::paymentMode.checkReceived'], $this->updateMode($eSubscriptionNew, Contract::WALLET), 'le brouillon passe en cagnotte avec un chèque reçu sur l\'ancienne souscription');
		$this->assertEquals([\ReloadAction::class, NULL], $this->updateMode($eSubscriptionNew, Contract::SALE), 'un mode qui pose des échéances est refusé au brouillon');

		$this->signNew($eSubscriptionNew);

		$this->assertEquals([$eSubscriptionNew['id'], TRUE], $this->checkOf($payment), 'le chèque reçu ne passe pas à la nouvelle souscription');

	}

	public function testAPaidCheckDoesNotHoldTheModeOfAChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$payment = SubscriptionPayment::model()->whereSubscription($eSubscription)->sort(['dueAt' => SORT_ASC])->getValue('id');

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->updateMode($eSubscriptionNew, Contract::WALLET), 'témoin : la dérogation du brouillon est refusée sans chèque');

		SubscriptionPaymentLib::receiveChecks(new \Collection([SubscriptionPaymentLib::getForPay($payment)]));
		SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($payment), $this->methodCash());

		$this->assertEquals([$eSubscription['id'], TRUE], $this->checkOf($payment), 'témoin : le chèque réglé n\'est plus noté reçu');

		$this->signNew($eSubscriptionNew);

		$this->assertEquals(Subscription::SIGNED, $this->statusOf($eSubscriptionNew), 'un chèque déjà réglé refuse la signature');

	}

	/** La dérogation au règlement, telle que le producteur la poste ; `NULL` revient au mode du contrat. */
	private function updateMode(Subscription $eSubscription, ?string $paymentMode): array {
		return $this->executePage('amap/subscription:doUpdatePayment', ['id' => $eSubscription['id'], 'paymentMode' => $paymentMode ?? '', 'invoicing' => '']);
	}

	private function statusOf(Subscription $eSubscription): string {
		return Subscription::model()->whereId($eSubscription)->getValue('status');
	}

	/** La souscription qui porte l'échéance, et si son chèque est toujours noté reçu. */
	private function checkOf(int $payment): array {

		$eSubscriptionPayment = SubscriptionPayment::model()
			->select(['subscription', 'checkReceivedAt'])
			->whereId($payment)
			->get();

		if($eSubscriptionPayment->empty()) {
			return [];
		}

		return [$eSubscriptionPayment['subscription']['id'], $eSubscriptionPayment['checkReceivedAt'] !== NULL];

	}

	/**
	 * La souscription remplacée n'a plus d'échéance : elle dit ce que la nouvelle règle encore pour elle, et
	 * se tait une fois ces échéances réglées. La nouvelle ne le dit pas d'elle-même.
	 */
	public function testTheReplacedSubscriptionSaysWhereItsDueIsSettled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$this->signNew($eSubscriptionNew);

		$owed = $this->amountsOf($eSubscription);
		$sentence = s("Le reste à régler, {value}, est compris dans les échéances de votre nouvelle souscription.", \util\TextUi::money($owed));

		$this->assertTrue($owed > 0.0, 'témoin : la souscription remplacée ne laisse rien à régler');

		$this->connect($this->userEmployee);

		$this->assertTrue(str_contains($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id']), $sentence), 'la souscription remplacée ne dit pas où se règle ce qu\'elle laisse');
		$this->assertFalse(str_contains($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscriptionNew['id']), 'dans les échéances de votre nouvelle souscription'), 'la nouvelle souscription renvoie à elle-même');

		$this->connect($this->userProducer);

		foreach(SubscriptionPaymentLib::getBySubscription($eSubscriptionNew) as $eSubscriptionPayment) {
			SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($eSubscriptionPayment['id']), $this->methodCash());
		}

		$this->connect($this->userEmployee);

		$this->assertFalse(str_contains($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id']), 'dans les échéances de votre nouvelle souscription'), 'la souscription remplacée demande encore ce que la nouvelle a réglé');

	}

	/**
	 * Au changement de formule, l'échéance dont le chèque est reçu passe à la nouvelle souscription, à
	 * sa date, à son montant et avec sa marque (`SubscriptionPaymentLib::moveMarkedBySubscription()`) :
	 * le producteur tient le chèque, qui ne repart pas en « à remettre ».
	 */
	public function testAReceivedCheckFollowsTheChangeOfFormula(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$dueAt = $this->getDeliveryDate($this->nth($cDistribution, 6));

		$this->connect($this->userProducer);

		$eSubscriptionPayment = SubscriptionPaymentLib::getForPay(SubscriptionPayment::model()->whereSubscription($eSubscription)->whereDueAt($dueAt)->getValue('id'));
		SubscriptionPaymentLib::receiveChecks(new \Collection([$eSubscriptionPayment]));

		$before = SubscriptionPayment::model()
			->select(['amount', 'checkReceivedAt'])
			->whereId($eSubscriptionPayment)
			->get();

		$this->signNew($eSubscriptionNew);

		$after = SubscriptionPayment::model()
			->select(['subscription', 'dueAt', 'amount', 'checkReceivedAt'])
			->whereId($eSubscriptionPayment)
			->get();

		$this->assertTrue($after->notEmpty(), 'le changement de formule supprime l\'échéance au chèque reçu');
		$this->assertEquals(
			[$eSubscriptionNew['id'], $dueAt, $before['amount'], $before['checkReceivedAt']],
			[$after['subscription']['id'], $after['dueAt'], $after['amount'], $after['checkReceivedAt']],
			'l\'échéance au chèque reçu ne passe pas telle quelle à la nouvelle souscription'
		);
		$this->assertEquals(1, SubscriptionPayment::model()->whereSubscription($eSubscriptionNew)->whereDueAt($dueAt)->count(), 'la nouvelle souscription porte une seconde échéance à la date du chèque reçu');

		// L'ancienne n'a rien réglé : l'échéancier de la nouvelle porte tout ce que les deux doivent, le
		// chèque reçu compris à son montant.
		$this->assertTrue(SubscriptionPaymentLib::getBySubscription($eSubscription)->empty(), 'témoin : l\'ancienne souscription garde une échéance');
		$this->assertEquals($this->amountsOf($eSubscription, $eSubscriptionNew), round(SubscriptionPaymentLib::getBySubscription($eSubscriptionNew)->sum('amount'), 2), 'l\'échéancier de la nouvelle souscription ne fait pas son montant dû');

		// La nouvelle fiche et « Changer de règlement » disent à part ce que l'ancienne laisse à régler :
		// le montant du contrat ne fait pas, à lui seul, la somme des échéances.
		$owed = $this->amountsOf($eSubscription);
		$row = '<dt>'.s("Dû pour le produit précédent").'</dt><dd>'.\util\TextUi::money($owed).'</dd>';
		$eProducer = $eSubscriptionNew['contract']['producer'];

		$this->tune($eSubscriptionNew['contract'], ['paymentCounts' => [1, 2, 3]]);

		$changes = SubscriptionPaymentLib::getCountChanges(SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection()));

		$this->assertEquals([$this->amountsOf($eSubscriptionNew), $owed], [$changes['amount'], $changes['carried']], '« Changer de règlement » compte le dû du produit précédent dans le montant du contrat');

		$this->connect($this->userProducer);

		$this->assertTrue(str_contains($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/souscriptions/'.$eSubscriptionNew['id']), $row), 'la fiche du producteur ne dit pas ce que l\'ancienne souscription laisse à régler');

		$this->connect($this->userEmployee);

		$this->assertTrue(str_contains($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscriptionNew['id']), $row), 'la fiche de l\'adhérent ne dit pas ce que l\'ancienne souscription laisse à régler');

		// « Résilier » annonce sur la nouvelle ce que l'ancienne laisse à régler, sans quoi son reste dû
		// dépasserait sans raison le montant du contrat, et la résiliation écrit ce reste.
		$endAt = $this->getDeliveryDate($this->nth($cDistribution, 9));

		SubscriptionLib::prepareCancel($eSubscriptionNew, $endAt);

		$canceled = $eSubscriptionNew['canceled'];
		$carried = $this->amountsOf($eSubscription);

		$this->assertTrue($carried > 0.0, 'témoin : l\'ancienne souscription ne laisse rien à régler');
		$this->assertEquals([$carried, round($canceled['amountAfter'] + $carried, 2)], [$canceled['carried'], $canceled['owed']], 'le reste dû annoncé ne porte pas ce que l\'ancienne souscription laisse à régler');

		$html = $this->getCancelPanel($eSubscriptionNew, $endAt);

		$this->assertTrue(str_contains($html, '<dt>'.s("Dû pour le produit précédent").'</dt><dd>'.\util\TextUi::money($carried).'</dd>'), 'le panneau ne dit pas ce que l\'ancienne souscription laisse à régler');

		$this->cancelAt($eSubscriptionNew, $this->nth($cDistribution, 9));

		$this->assertEquals($canceled['owed'], round(SubscriptionPaymentLib::getBySubscription($eSubscriptionNew)->sum('amount'), 2), 'la résiliation n\'écrit pas le reste dû que le panneau annonce');

	}

	/**
	 * L'ancienne souscription a réglé plus que ses paniers : la nouvelle reprend le surplus, que
	 * « Résilier » compte dans le déjà réglé et retire du reste dû.
	 */
	public function testThePanelSaysWhatTheFormerProductPaidAbove(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$this->connect($this->userProducer);

		$eSubscriptionPayment = SubscriptionPaymentLib::getForPay(SubscriptionPayment::model()->whereSubscription($eSubscription)->whereDueAt($this->getDeliveryDate($this->nth($cDistribution, 0)))->getValue('id'));

		$this->assertEquals(NULL, $this->executePage('amap/subscriptionPayment:doPay', ['id' => $eSubscriptionPayment['id'], 'method' => $this->methodCash()])[1], 'témoin : la première échéance n\'est pas réglée');

		$this->signNew($eSubscriptionNew);

		$surplus = round($eSubscriptionPayment['amount'] - $this->amountsOf($eSubscription), 2);

		$this->assertTrue($surplus > 0.0, 'témoin : l\'ancienne souscription n\'a pas réglé plus que ses paniers');

		$this->tune($eSubscriptionNew['contract'], ['paymentCounts' => [1, 2, 3]]);

		$changes = SubscriptionPaymentLib::getCountChanges(SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection()));

		$this->assertEquals(
			[$this->amountsOf($eSubscriptionNew), -$surplus, round($this->amountsOf($eSubscriptionNew) - $surplus, 2)],
			[$changes['amount'], $changes['carried'], $changes['remaining']],
			'« Changer de règlement » retire du montant du contrat ce que l\'ancienne souscription a réglé en trop'
		);

		$this->connect($this->userProducer);

		$this->assertTrue(
			str_contains($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eSubscriptionNew['contract']['producer']['id'].'/souscriptions/'.$eSubscriptionNew['id']), '<dt>'.s("Réglé en trop pour le produit précédent").'</dt><dd>'.\util\TextUi::money($surplus).'</dd>'),
			'la fiche ne dit pas ce que l\'ancienne souscription a réglé en trop'
		);

		$html = $this->getCancelPanel($eSubscriptionNew, $this->getDeliveryDate($this->nth($cDistribution, 18)));

		$this->assertTrue(str_contains($html, '<dt>'.s("Déjà réglé").'</dt><dd>'.\util\TextUi::money($surplus).'</dd>'), 'le panneau ne dit pas ce que l\'ancienne souscription a réglé en trop');
		$this->assertTrue(str_contains($html, '<dt>'.s("Reste à régler").'</dt><dd>'.\util\TextUi::money(round($eSubscriptionNew['canceled']['amountAfter'] - $surplus, 2)).'</dd>'), 'le reste à régler ne retire pas ce que l\'ancienne souscription a réglé en trop');

		$eSubscriptionRead = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());
		$productChanges = SubscriptionPaymentLib::getProductChanges($eSubscriptionRead);

		$this->assertEquals(
			[$this->amountsOf($eSubscriptionNew), $this->amountsOf($eSubscriptionNew), 0.0, -$surplus],
			[$productChanges['amountBefore'], $productChanges['amount'], $productChanges['amountGap'], $productChanges['carried']],
			'« Changer de produit » retire du montant du contrat ce que l\'ancienne souscription a réglé en trop'
		);

		$eSubscriptionRead['productChanges'] = $productChanges;

		$this->assertTrue(
			str_contains(html_entity_decode(new SubscriptionUi()->getProductChanges($eSubscriptionRead), ENT_QUOTES), s("Réglé en trop pour le produit précédent")),
			'« Changer de produit » ne dit pas ce que l\'ancienne souscription a réglé en trop'
		);

	}

	/** Le panneau « Résilier » du producteur pour cette dernière distribution. */
	private function getCancelPanel(Subscription $eSubscription, string $endAt): string {

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/subscription:cancel', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER, 'endAt' => $endAt], 'GET');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$eSubscription['canceled'] = $data->e['canceled'];

		return new SubscriptionUi()->cancel($data->e, $data->cDistribution)->body;

	}

	/** La résiliation par le bureau, depuis la liste du collectif, retire le brouillon de même. */
	public function testABureauCancelRemovesTheDraft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$this->connect(self::USER);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/subscription:doCancel', ['id' => $eSubscription['id'], 'endAt' => $this->nth($cDistribution, 5)['shopDate']['deliveryDate'], 'canceledReason' => 'zzTest bureau', 'canceledBy' => Subscription::AMAP, 'notify' => '0']),
			'témoin : le bureau ne résilie pas l\'ancienne souscription'
		);

		$this->assertRemoved($eContract, $eSubscription, $eSubscriptionNew, $cDistribution);

	}

	/**
	 * Le brouillon d'un changement supprimé depuis la fiche emporte l'accord qui l'a ouvert, et le refus
	 * d'une demande plus ancienne ne redevient pas le dernier mot que lit l'adhérent.
	 */
	public function testADeletedChangeDraftTakesItsAgreement(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene(schedule: TRUE);

		$eSubscriptionRequestRefused = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequestRefused['id'], 'refusedReason' => 'zzTest refus']), 'témoin : le producteur ne refuse pas le changement');

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/subscription:doDelete', ['id' => $eSubscriptionNew['id']])[0], 'témoin : le producteur ne supprime pas le brouillon');

		$this->assertTrue(SubscriptionRequestLib::getAcceptedByNew($eSubscriptionNew, ['id'])->empty(), 'la suppression du brouillon laisse l\'accord qui le désigne');
		$this->assertTrue(SubscriptionRequestLib::getAcceptedUnsignedBySubscription($eSubscription)->empty(), 'l\'ancienne souscription attend encore la signature d\'un brouillon supprimé');
		$this->assertTrue(SubscriptionRequestLib::getRefusedLastBySubscription($eSubscription)->empty(), 'le refus d\'avant l\'accord redevient le dernier mot du producteur');

		// L'adhérent, à qui plus rien n'attend, demande de nouveau un changement.
		$this->assertTrue($this->requested($eSubscription, $eProductOther)->notEmpty(), 'l\'adhérent ne peut pas demander de nouveau un changement');

	}

	/**
	 * La signature relit l'ancienne souscription sous ses verrous : une demande préparée quand
	 * l'ancienne était encore signée, et signée par le Lib après la résiliation qui a retiré son
	 * brouillon, est refusée sans rien écrire.
	 */
	public function testALockedRereadRefusesACancelAfterThePreparation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$eSubscriptionNewRead = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());
		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedForSignature($eSubscriptionNewRead);

		$this->assertEquals(Subscription::SIGNED, $eSubscriptionRequest['subscription']['status'], 'témoin : la demande préparée ne voit pas l\'ancienne souscription signée');

		$this->cancelAt($eSubscription, $this->nth($cDistribution, 5));

		$eSubscriptionCanceled = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt', 'canceledAt']);
		$payments = $this->paymentsOf($eSubscription);

		$fw = new \FailWatch();

		try {
			SubscriptionRequestLib::sign($eSubscriptionRequest, $eSubscriptionNewRead, $this->consent());
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('SubscriptionRequest::subscription.canceledSince'), 'la signature par le Lib n\'est pas refusée pour la résiliation posée après la préparation');

		$this->assertEquals(
			[TRUE, []],
			[SubscriptionLib::getById($eSubscriptionNew['id'], ['id'])->empty(), $this->datesBySubscription($eSubscriptionNew)],
			'la signature refusée écrit sur la nouvelle souscription retirée'
		);

		$eSubscriptionAfter = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt', 'canceledAt']);

		$this->assertEquals(
			[$eSubscriptionCanceled['status'], $eSubscriptionCanceled['endAt'], $eSubscriptionCanceled['canceledAt']],
			[$eSubscriptionAfter['status'], $eSubscriptionAfter['endAt'], $eSubscriptionAfter['canceledAt']],
			'la signature refusée réécrit l\'ancienne souscription résiliée'
		);

		$this->assertEquals($payments, $this->paymentsOf($eSubscription), 'la signature refusée, qui se conclut par commit(), change les échéances de l\'ancienne souscription');

	}

	/**
	 * L'adhérent demande une autre formule, le producteur résilie sa souscription à une date à venir
	 * depuis sa fiche, puis accepte la demande depuis la page qu'il avait laissée ouverte.
	 */
	public function testARequestOnACanceledSubscriptionIsNotAccepted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);
		$pathProducer = 'ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/souscriptions/'.$eSubscription['id'];
		$pathCustomer = 'amap/'.$this->amap.'/souscriptions/'.$eSubscription['id'];

		$this->assertEquals([TRUE, TRUE], $this->showsRequest($pathProducer, $pathCustomer), 'témoin : une des deux fiches ne porte pas la demande qui attend');

		$this->cancelAt($eSubscription, $this->nth($cDistribution, 5));

		$this->assertEquals([FALSE, FALSE], $this->showsRequest($pathProducer, $pathCustomer), 'la fiche d\'une souscription résiliée porte encore la demande, chez le producteur ou chez l\'adhérent');

		$this->connect($this->userProducer);

		$this->assertEquals('SubscriptionRequest::subscription.canceled', $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']])[1], 'l\'accord n\'est pas refusé pour la résiliation');

		$this->assertEquals(0, Subscription::model()->whereContract($eContract)->whereStatus(Subscription::DRAFT)->count(), 'l\'accord refusé ouvre un brouillon');
		$this->assertEquals(SubscriptionRequest::WAITING, SubscriptionRequestLib::getById($eSubscriptionRequest['id'], ['status'])['status'], 'l\'accord refusé répond à la demande');

	}

	/** Ce que la fiche du producteur, puis celle de l'adhérent, portent de la demande qui attend. */
	private function showsRequest(string $pathProducer, string $pathCustomer): array {

		$this->connect($this->userProducer);
		$producer = str_contains($this->renderRoute($pathProducer), 'subscriptionRequest:doAccept');

		$this->connect($this->userEmployee);
		$customer = str_contains($this->renderRoute($pathCustomer), 'subscriptionRequest:doWithdraw');

		return [$producer, $customer];

	}

	/**
	 * Un panneau de signature ouvert avant que le brouillon parte, par la résiliation de l'ancienne
	 * souscription ou par la fiche du producteur, dit que le changement a été retiré au lieu du 404 du
	 * cadriciel, et rien ne s'écrit (décision du 17/11). Seul le panneau d'un changement le dit : un autre
	 * identifiant absent garde le 404.
	 */
	public function testASignOfARemovedChangeDraftIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene(schedule: TRUE);

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		// La route de signature ne dit le retrait que sur la demande postée : le champ est son contrat.
		$this->assertTrue(str_contains($this->signPanel($eSubscriptionNew), 'name="request"'), 'le panneau de signature d\'un changement ne poste pas la demande qui l\'a ouvert');

		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedByNew($eSubscriptionNew, ['id']);

		$this->cancelAt($eSubscription, $this->nth($cDistribution, 0));

		$eSubscriptionCanceled = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt', 'canceledAt']);
		$payments = $this->paymentsOf($eSubscription);

		$this->connect($this->userProducer);

		$this->assertEquals(
			[\FailAction::class, 'SubscriptionRequest::removed'],
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id'], 'request' => $eSubscriptionRequest['id']] + $this->consent()),
			'la signature d\'un changement retiré par la résiliation ne dit pas qu\'il a été retiré'
		);

		$eSubscriptionAfter = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt', 'canceledAt']);

		$this->assertEquals(
			[$eSubscriptionCanceled['status'], $eSubscriptionCanceled['endAt'], $eSubscriptionCanceled['canceledAt']],
			[$eSubscriptionAfter['status'], $eSubscriptionAfter['endAt'], $eSubscriptionAfter['canceledAt']],
			'la signature refusée réécrit l\'ancienne souscription résiliée'
		);

		$this->assertEquals($payments, $this->paymentsOf($eSubscription), 'la signature refusée change les échéances de l\'ancienne souscription');
		$this->assertEquals([], $this->datesBySubscription($eSubscriptionNew), 'la signature refusée écrit des dates sur le brouillon retiré');

		$this->assertEquals(
			\NotExistsAction::class,
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent())[0],
			'témoin : sans la demande, la signature d\'un brouillon absent ne rend plus le 404'
		);

		// Qui ne peut pas suivre la souscription que visait la demande n'apprend rien de plus que le 404.
		$this->connect($this->seedUser('zztest.inconnu@example.org', 'Inconnu')['id']);

		$this->assertFalse(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())->canFollow(), 'témoin : un compte sans lien avec l\'AMAP suit la souscription de l\'adhérente');

		$this->assertEquals(
			\NotExistsAction::class,
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id'], 'request' => $eSubscriptionRequest['id']] + $this->consent())[0],
			'la signature dit le retrait d\'un changement à qui ne suit pas la souscription'
		);

	}

	/** Le brouillon supprimé par la fiche du producteur, panneau de signature ouvert : le même refus. */
	public function testASignOfADeletedChangeDraftIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene(schedule: TRUE);

		$eSubscriptionRequestRefused = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequestRefused['id'], 'refusedReason' => 'zzTest refus']), 'témoin : le producteur ne refuse pas le changement');

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);
		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedByNew($eSubscriptionNew, ['id']);

		$this->connect($this->userProducer);

		$this->assertEquals(\RedirectAction::class, $this->executePage('amap/subscription:doDelete', ['id' => $eSubscriptionNew['id']])[0], 'témoin : le producteur ne supprime pas le brouillon');

		$this->assertEquals(
			[\FailAction::class, 'SubscriptionRequest::removed'],
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id'], 'request' => $eSubscriptionRequest['id']] + $this->consent()),
			'la signature d\'un changement supprimé par la fiche ne dit pas qu\'il a été retiré'
		);

		// Une demande qui n'a pas été retirée, ici refusée, ne fait rien dire d'un brouillon absent.
		$this->assertEquals(
			\NotExistsAction::class,
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id'], 'request' => $eSubscriptionRequestRefused['id']] + $this->consent())[0],
			'la signature dit le retrait d\'un changement sur une demande refusée'
		);

		// Ni sur une demande que l'adhérente a retirée elle-même avant toute réponse, qui n'a jamais
		// ouvert de brouillon.
		$eSubscriptionRequestWithdrawn = $this->requested($eSubscription, $eProductOther);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doWithdraw', ['id' => $eSubscriptionRequestWithdrawn['id']]), 'témoin : l\'adhérente ne retire pas sa demande');

		$this->assertEquals(
			\NotExistsAction::class,
			$this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id'], 'request' => $eSubscriptionRequestWithdrawn['id']] + $this->consent())[0],
			'la signature dit le retrait d\'un changement sur une demande retirée par l\'adhérente avant toute réponse'
		);

		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscription['id'], ['status'])['status'], 'la signature refusée change l\'ancienne souscription');

	}

	/**
	 * Le panneau de résiliation de l'ancienne souscription porte le changement accepté qui attend sa
	 * signature, et qu'il retirera ; celui d'une souscription sans changement n'en porte pas.
	 */
	public function testWhatTheFirstSubscriptionPaidGoesToTheNext(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene(schedule: TRUE);

		$this->connect($this->userProducer);

		$eSubscriptionPayment = SubscriptionPaymentLib::getBySubscription($eSubscription)->first();
		$paid = $eSubscriptionPayment['amount'];

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doPay', ['id' => $eSubscriptionPayment['id'], 'method' => $this->methodCash()]), 'témoin : le producteur ne note pas l\'échéance réglée');

		$this->signNew($eSubscriptionNew);

		$this->assertTrue($paid > $this->amountsOf($eSubscription), 'témoin : l\'échéance réglée ne dépasse pas les paniers de l\'ancienne souscription');
		$this->assertEquals([$paid, 0.0], $this->reservedAndOverpaid($eSubscription), 'ce que l\'ancienne souscription a réglé de plus que ses paniers se lit en trop, alors que la nouvelle l\'attend');

		$this->cancelAt($eSubscriptionNew, $this->nth($cDistribution, 4));

		$due = $this->amountsOf($eSubscription, $eSubscriptionNew);

		$this->assertTrue($due < $paid, 'témoin : les deux souscriptions doivent encore plus que l\'échéance réglée');
		$this->assertEquals([$due, round($paid - $due, 2)], $this->reservedAndOverpaid($eSubscription), 'le trop-versé des deux souscriptions n\'est pas compté une fois');

	}

	/** Ce que les échéances de l'adhérent réservent de sa cagnotte, et ce qu'elles ont versé en trop. */
	private function reservedAndOverpaid(Subscription $eSubscription): array {

		$eCustomer = \selling\Customer::model()
			->select(['id', 'structure', 'user', 'wallet'])
			->whereId(SubscriptionLib::getById($eSubscription['id'], ['customerProducer'])['customerProducer'])
			->get();

		WalletLib::fillCoverage($eCustomer);

		return [$eCustomer['balanceReserved'], $eCustomer['overpaid']];

	}

	public function testTheCancelPanelCarriesTheChangeItRemoves(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene(schedule: TRUE);

		$this->connect($this->userProducer);

		$this->assertTrue($this->cancelPanelData($eSubscription)->e['eSubscriptionRequestChange']->empty(), 'le panneau de résiliation porte un changement qui n\'existe pas');

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$eSubscriptionRequestChange = $this->cancelPanelData($eSubscription)->e['eSubscriptionRequestChange'];

		$this->assertTrue($eSubscriptionRequestChange->notEmpty(), 'le panneau de résiliation ne porte pas le changement accepté qu\'il retirera');

		if($eSubscriptionRequestChange->notEmpty()) {
			$this->assertEquals(
				[$eSubscriptionNew['id'], $eProductOther['id']],
				[$eSubscriptionRequestChange['subscriptionNew']['id'], $eSubscriptionRequestChange['product']['id']],
				'le panneau de résiliation porte un autre changement que celui qu\'il retirera'
			);
		}

	}

	/**
	 * La signature tient le verrou de l'AMAP, celui des gestes qui recomptent les échéances de ses
	 * souscriptions ou en retirent des dates (`SubscriptionLib::cancel()`, l'annulation d'une
	 * distribution par le bureau) : elle les attend, et ce qu'elle lit ensuite est ce qu'ils ont
	 * écrit. Éprouvé par une course réelle sur un changement posé sur le contrat des courses.
	 */
	public function testTheSignatureWaitsForTheAmapLock(): void {

		if($this->assertRace() === FALSE) {
			return;
		}

		$eSubscriptionNew = $this->raceChange();

		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->raceAmap.']));',
			fn() => SubscriptionLib::sign($eSubscriptionNew, $this->consent()),
			'la signature d\'un changement n\'attend pas le verrou de l\'AMAP'
		);

		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscriptionNew['id'], ['status'])['status'], 'témoin : la signature du changement n\'écrit rien après l\'attente');

	}

	/**
	 * La première distribution de la nouvelle formule se relit sous les verrous de la signature : la
	 * distribution que la demande préparée désignait, annulée par le bureau entre la préparation et
	 * la signature, laisse la nouvelle partir de la suivante, et l'ancienne s'arrête la veille de
	 * celle-ci.
	 */
	public function testADistributionCanceledMeanwhileMovesTheSwitch(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$eSubscriptionNewRead = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());
		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedForSignature($eSubscriptionNewRead);

		$this->assertEquals($this->nth($cDistribution, 3)['id'], $eSubscriptionRequest['eDistributionFirst']['id'], 'témoin : la demande préparée ne part pas du quatrième jeudi');

		$this->connect(self::USER);

		$cDistributionCanceled = DistributionLib::getByIds([$this->nth($cDistribution, 3)['id']]);

		DistributionLib::prepareCancelCollection($cDistributionCanceled);
		DistributionLib::cancelCollection($cDistributionCanceled);

		$this->connect($this->userEmployee);

		SubscriptionRequestLib::sign($eSubscriptionRequest, $eSubscriptionNewRead, $this->consent());

		$dateNext = $this->nth($cDistribution, 4)['shopDate']['deliveryDate'];

		$this->assertEquals(
			[$dateNext, new \DateTimeImmutable($dateNext)->modify('-1 day')->format('Y-m-d')],
			[SubscriptionLib::getById($eSubscriptionNew['id'], ['startAt'])['startAt'], SubscriptionLib::getById($eSubscription['id'], ['endAt'])['endAt']],
			'la signature part d\'une distribution annulée depuis la préparation de la demande, ou arrête l\'ancienne souscription avant elle'
		);

	}

	/**
	 * Après la bascule, l'ancienne souscription s'arrête la veille de la nouvelle formule. Sa
	 * résiliation ne la prolonge pas : le panneau ne propose que les dates jusqu'à sa fin, dont il
	 * reste toujours une, et une fin plus tardive, postée par un panneau ouvert avant la signature,
	 * est refusée avec la date de la fin sans rien écrire (décision du 17/11).
	 */
	public function testACancelDoesNotExtendASwitchedSubscription(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);

		$endAt = new \DateTimeImmutable($this->nth($cDistribution, 3)['shopDate']['deliveryDate'])->modify('-1 day')->format('Y-m-d');

		$this->connect($this->userProducer);

		$this->assertTrue(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())->assertCancel(), 'la fiche de l\'ancienne souscription ne propose plus la résiliation, qui a encore des dates à choisir');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('amap/subscription:cancel', ['id' => $eSubscription['id']], 'GET'));

		$this->assertTrue($data->cDistribution->notEmpty(), 'le panneau de résiliation de l\'ancienne souscription ne propose aucune date');
		$this->assertTrue($data->cDistribution->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] > $endAt)->empty(), 'le panneau de résiliation propose une date après la fin de l\'ancienne souscription');

		$this->assertEquals(
			[\FailAction::class, 'Subscription::endAt.extended'],
			$this->executePage('amap/subscription:doCancel', ['id' => $eSubscription['id'], 'endAt' => $this->nth($cDistribution, 5)['shopDate']['deliveryDate'], 'canceledReason' => 'zzTest résiliation']),
			'une résiliation prolonge l\'ancienne souscription au-delà de sa fin'
		);

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], ['status', 'endAt']);

		$this->assertEquals([Subscription::SIGNED, $endAt], [$eSubscriptionRead['status'], $eSubscriptionRead['endAt']], 'la résiliation refusée écrit l\'ancienne souscription');

	}

	public function testTheSignatureSchedulesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene();

		$walletsBefore = $this->countWallets($eSubscription);

		$this->signNew($eSubscriptionNew);

		$this->assertTrue(SubscriptionPaymentLib::getBySubscription($eSubscription)->empty(), 'la signature pose une échéance sur l\'ancienne souscription');
		$this->assertTrue(SubscriptionPaymentLib::getBySubscription($eSubscriptionNew)->empty(), 'la signature pose une échéance sur la nouvelle souscription');
		$this->assertEquals($walletsBefore, $this->countWallets($eSubscription), 'la signature écrit une ligne sur la cagnotte déjà ouverte');

	}

	/**
	 * Les deux souscriptions d'un changement de formule signé sortent de la cagnotte par dérogation :
	 * aucune ne repose son échéancier sur le calendrier du contrat, comme au changement de règlement
	 * du contrat (`SubscriptionPaymentLib::synchronizeByContract()`).
	 */
	public function testADerogationKeepsTheScheduleOfAChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, , , , $eSubscriptionNew] = $this->switchScene();

		$this->signNew($eSubscriptionNew);

		$this->connect($this->userProducer);

		foreach(['l\'ancienne' => $eSubscription, 'la nouvelle' => $eSubscriptionNew] as $which => $eSubscriptionChanged) {

			$this->assertEquals(
				[\ReloadAction::class, NULL],
				$this->executePage('amap/subscription:doUpdatePayment', ['id' => $eSubscriptionChanged['id'], 'paymentMode' => Contract::SALE, 'invoicing' => '']),
				'témoin : la dérogation de '.$which.' souscription à la distribution est refusée'
			);

			$this->assertEquals(Contract::SALE, SubscriptionLib::getById($eSubscriptionChanged['id'], ['paymentMode'])['paymentMode'], 'témoin : '.$which.' souscription ne déroge pas');
			$this->assertTrue(SubscriptionPaymentLib::getBySubscription($eSubscriptionChanged)->empty(), 'la dérogation repose l\'échéancier de '.$which.' souscription du changement');

		}

	}

	/**
	 * Une formule moins chère après une cagnotte : rien n'a été réglé d'avance, donc rien ne dépasse
	 * la nouvelle saison. Ni le titulaire ni le producteur n'ont d'excédent à choisir.
	 */
	public function testAWalletChangeSignsWithoutTheExcessChoice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->changeScene();

		$eSubscriptionNew = $this->accepted($eSubscription, $this->formula($eContract, 1.0));

		$this->connect($this->userEmployee);

		$this->assertFalse(str_contains($this->signPanel($eSubscriptionNew), 'name="excess"'), 'le panneau du titulaire demande le choix de l\'excédent');

		$this->connect($this->userProducer);

		$this->assertFalse(str_contains($this->signPanel($eSubscriptionNew), 'name="excess"'), 'le panneau du producteur propose le choix de l\'excédent');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()), 'la signature du producteur est refusée');
		$this->assertTrue(SubscriptionPaymentLib::getBySubscription($eSubscription)->empty() and SubscriptionPaymentLib::getBySubscription($eSubscriptionNew)->empty(), 'la signature pose une échéance');

	}

	/**
	 * Le délai de souscription du contrat ne ferme pas le brouillon d'un accord : le changement suit
	 * son propre délai, et l'adhérent signe tant qu'une distribution peut servir la nouvelle formule.
	 */
	public function testAChangeDraftSignsAfterTheSubscriptionDeadline(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		// Sans `build()`, qui ne vérifierait que la forme de la date : le décor veut un contrat clos
		// aux souscriptions, pas le formulaire des réglages.
		$eContract['subscriptionEndAt'] = $this->day(-1);
		ContractLib::update($eContract, ['subscriptionEndAt']);

		$this->connect($this->userEmployee);

		$eSubscriptionNew = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());

		$this->assertFalse($eSubscriptionNew->canSubscribe(), 'témoin : le contrat est encore ouvert aux souscriptions');
		$this->assertTrue($eSubscriptionNew->canSign(), 'le délai de souscription ferme la signature du brouillon de l\'accord');

		$this->signNew($eSubscriptionNew);

		$this->assertEquals(Subscription::SIGNED, SubscriptionLib::getById($eSubscriptionNew['id'], ['status'])['status'], 'le brouillon de l\'accord ne se signe pas après le délai de souscription');

	}

	/**
	 * La cagnotte que la première signature a ouverte, le producteur l'a fermée entre-temps : la
	 * signature du changement la rouvre à zéro, comme toute signature d'un contrat en cagnotte.
	 */
	public function testTheChangeSignatureOpensTheWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$eCustomerProducer = $this->inStructure($this->structureProducerOf($eSubscription), function() use($eSubscription) {

			$eCustomerProducer = \selling\CustomerLib::getById(Subscription::model()->select(['customerProducer'])->whereId($eSubscription)->get()['customerProducer']['id']);

			\payment\WalletLib::disable($eCustomerProducer);

			return $eCustomerProducer;

		});

		$this->assertEquals(NULL, $this->walletOf($eCustomerProducer), 'témoin : la cagnotte de l\'adhérent n\'est pas fermée');

		$openings = $this->countOpenings($eCustomerProducer);

		$this->signNew($eSubscriptionNew);

		$this->assertEquals(0.0, $this->walletOf($eCustomerProducer), 'la signature du changement n\'ouvre pas la cagnotte à zéro');
		$this->assertEquals($openings + 1, $this->countOpenings($eCustomerProducer), 'la signature du changement n\'écrit pas une ligne d\'ouverture, et une seule');

	}

	/**
	 * Deux accords envoyés ensemble passent tous les deux la porte de la page : le second se rejoue sur
	 * une demande lue avant que le premier n'écrive, et c'est la relecture sous verrou qui le refuse.
	 */
	public function testTwoSimultaneousAcceptsOpenOneDraft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$eSubscriptionRequestFirst = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());
		$eSubscriptionRequestSecond = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());

		$fw = new \FailWatch();

		foreach([$eSubscriptionRequestFirst, $eSubscriptionRequestSecond] as $eSubscriptionRequestEach) {
			$this->assertTrue($eSubscriptionRequestEach->assertAnswer(), 'témoin : la porte ne laisse pas passer les deux accords');
			SubscriptionRequestLib::prepareChange($eSubscriptionRequestEach);
		}

		SubscriptionRequestLib::accept($eSubscriptionRequestFirst);

		$this->assertTrue($fw->ok(), 'le premier accord est refusé');

		SubscriptionRequestLib::accept($eSubscriptionRequestSecond);

		$this->assertTrue($fw->has('SubscriptionRequest::answered'), 'le second accord n\'est pas refusé pour la réponse déjà donnée');
		$this->assertEquals(1, Subscription::model()->whereContract($eSubscription['contract'])->whereCustomer($eSubscription['customer'])->whereStatus(Subscription::DRAFT)->count(), 'deux brouillons naissent de la même demande');

	}

	public function testTheProducerRefusesWithAWord(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$this->assertEquals(\ViewAction::class, $this->executePage('amap/subscriptionRequest:refuse', ['id' => $eSubscriptionRequest['id']], 'GET')[0], 'le panneau du refus ne s\'ouvre pas');

		$this->assertEquals([\FailAction::class, 'SubscriptionRequest::refusedReason.missing'], $this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequest['id'], 'refusedReason' => '']), 'le producteur refuse sans un mot');
		$this->assertEquals(SubscriptionRequest::WAITING, $this->status($eSubscriptionRequest), 'un refus sans mot change la demande');

		$action = $this->executePageAction('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequest['id'], 'refusedReason' => 'Plus de petits paniers cette saison']);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'le refus est refusé');
		$this->assertEquals('SubscriptionRequest::refused', new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action), 'le refus ne reçoit pas son message');

		$eSubscriptionRequest = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());

		$this->assertEquals([SubscriptionRequest::REFUSED, 'Plus de petits paniers cette saison', $this->userProducer], [$eSubscriptionRequest['status'], $eSubscriptionRequest['refusedReason'], $eSubscriptionRequest['answeredBy']['id']], 'la demande n\'est pas refusée avec le mot du producteur');
		$this->assertTrue($eSubscriptionRequest['subscriptionNew']->empty(), 'un refus ouvre une souscription');

		$mail = implode(' ', MailUi::getSubscriptionRequestRefusedMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest)));

		$this->assertTrue(str_contains($mail, 'Plus de petits paniers cette saison'), 'l\'e-mail de refus ne porte pas le mot du producteur');

		$this->connect($this->userEmployee);

		$this->assertTrue($this->prepared($eSubscription)->acceptCreate(), 'un refus empêche l\'adhérent de demander de nouveau');

	}

	public function testTheMemberReadsTheLastRefusalUntilTheNextRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$this->assertTrue($this->refused($eSubscription)->empty(), 'la fiche dit un refus sans demande');

		$eSubscriptionRequestChange = $this->requested($eSubscription, $eProductOther);

		$this->assertTrue($this->refused($eSubscription)->empty(), 'la fiche dit refusée une demande qui attend');

		$this->connect($this->userProducer);
		$this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequestChange['id'], 'refusedReason' => 'Plus de petits paniers cette saison']);

		$eSubscriptionRequestRefused = $this->refused($eSubscription);

		$this->assertEquals(
			[$eSubscriptionRequestChange['id'], SubscriptionRequest::CHANGE, 'Plus de petits paniers cette saison', $eProductOther['name'], TRUE],
			[$eSubscriptionRequestRefused['id'], $eSubscriptionRequestRefused['type'], $eSubscriptionRequestRefused['refusedReason'], $eSubscriptionRequestRefused['product']['name'], $eSubscriptionRequestRefused['answeredAt'] !== NULL],
			'la fiche ne lit pas le refus du changement, sa date et le mot du producteur'
		);

		// Un arrêt demandé ensuite remplace le refus, puis son propre refus se lit à la place.
		$this->connect($this->userEmployee);

		$eDistribution = $this->nth(SubscriptionRequestLib::getNewStop(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()))['cDistributionOpen'], 2);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'type' => SubscriptionRequest::STOP, 'distribution' => $eDistribution['id']]), 'témoin : l\'arrêt de l\'adhérent est refusé');

		$this->assertTrue($this->refused($eSubscription)->empty(), 'le refus du changement reste après une nouvelle demande');

		$eSubscriptionRequestStop = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

		$this->connect($this->userProducer);
		$this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequestStop['id'], 'refusedReason' => 'Engagement sur la saison']);

		$eSubscriptionRequestRefused = $this->refused($eSubscription);

		$this->assertEquals(
			[$eSubscriptionRequestStop['id'], SubscriptionRequest::STOP, 'Engagement sur la saison'],
			[$eSubscriptionRequestRefused['id'], $eSubscriptionRequestRefused['type'], $eSubscriptionRequestRefused['refusedReason']],
			'la fiche ne lit pas le refus de l\'arrêt'
		);

	}

	public function testOnlyTheProducerAnswers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		$this->connect($this->userEmployee);

		$this->assertEquals([\NotAllowedAction::class, 'canAnswer'], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'l\'adhérent accepte sa propre demande');
		$this->assertEquals([\NotAllowedAction::class, 'canAnswer'], $this->executePage('amap/subscriptionRequest:doRefuse', ['id' => $eSubscriptionRequest['id'], 'refusedReason' => 'Non']), 'l\'adhérent refuse sa propre demande');

		$this->connect(self::USER);

		$this->assertEquals([\NotAllowedAction::class, 'canAnswer'], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'le bureau de l\'AMAP accepte à la place du producteur');

		$this->assertEquals(SubscriptionRequest::WAITING, $this->status($eSubscriptionRequest), 'la demande a changé sans réponse du producteur');

	}

	/**
	 * Le cas du décor de recette (demande semée sur 235205 et 235208, partie du 15/10 dont la vente
	 * est née) : la vente de la distribution de la demande naît pendant qu'elle attend.
	 */
	public function testAWaitingRequestSlidesWhenItsSaleIsBorn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		$eDistributionFirst = $this->nth($cDistribution, 0);
		$eDistributionNext = $this->nth($cDistribution, 1);

		$this->assertEquals($eDistributionFirst['id'], $eSubscriptionRequest['distribution']['id'], 'témoin : la demande ne part pas de la prochaine distribution');

		$eShopDate = $eDistributionFirst['shopDate'];
		$dueAt = SaleLib::getDueAt($eShopDate, ['saleDelay' => $eContract['saleDelay'], 'deadline' => $eContract->getDeadline($this->slotted($eDistributionFirst))]);

		$this->assertTrue($dueAt !== NULL and substr($dueAt, 0, 10) < $eShopDate['deliveryDate'], 'témoin : la vente de la première distribution ne naît pas avant sa livraison');

		$this->setClock(new \DateTimeImmutable($dueAt)->modify('-1 minute')->format('Y-m-d H:i:s'));

		$this->assertEquals($eDistributionFirst['id'], $this->waiting($eSubscription)['eDistributionFirst']['id'], 'la demande glisse avant que la vente ne naisse');

		$this->setClock(new \DateTimeImmutable($dueAt)->modify('+1 minute')->format('Y-m-d H:i:s'));

		$this->assertEquals($eDistributionNext['id'], $this->waiting($eSubscription)['eDistributionFirst']['id'], 'la demande ne glisse pas à la distribution suivante quand la vente de la sienne est née');

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id'], ['id' => $this->amap, 'subscription' => $eSubscription['id']]);

		$this->assertEquals($eDistributionNext['id'], $data->eSubscriptionRequestStop['eSubscriptionRequestWaiting']['eDistributionFirst']['id'], 'la fiche de l\'adhérent ne prépare pas la date où la demande a glissé');

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'l\'accord d\'une demande qui a glissé est refusé');

		$eSubscriptionRequest = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());

		$this->assertEquals($eDistributionNext['id'], $eSubscriptionRequest['distribution']['id'], 'la demande acceptée garde la distribution dont la vente est née');
		$this->assertEquals($eDistributionNext['shopDate']['deliveryDate'], SubscriptionLib::getById($eSubscriptionRequest['subscriptionNew']['id'], ['startAt'])['startAt'], 'la nouvelle souscription part de la distribution dont la vente est née');

	}

	/**
	 * Une formule à prix négatif ne s'offre pas au changement : l'accord la refuserait
	 * (`Subscription::product.negative`), et la demande se refuse dès l'envoi.
	 */
	public function testANegativeFormulaIsNotOfferedToChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$this->connect(self::USER);
		$eProductDeposit = $this->formula($eContract, -1.0);

		$this->connect($this->userEmployee);

		$eSubscriptionRequest = SubscriptionRequestLib::getNewChange($eSubscription);
		SubscriptionRequestLib::prepareChange($eSubscriptionRequest);

		$this->assertEquals(
			[TRUE, FALSE],
			[$eSubscriptionRequest['cContractProductOffered']->offsetExists($eProductOther['id']), $eSubscriptionRequest['cContractProductOffered']->offsetExists($eProductDeposit['id'])],
			'la formule à prix négatif s\'offre au changement, ou la formule témoin ne s\'offre plus'
		);

		$this->assertTrue($this->executePageAction('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductDeposit['id']]) instanceof \FailAction, 'la demande d\'une formule à prix négatif passe');
		$this->assertTrue(SubscriptionRequestLib::getWaitingBySubscription($eSubscription)->empty(), 'la demande refusée attend l\'accord du producteur');

	}

	public function testTheProducerHomeSaysTheRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$this->requested($eSubscription, $eProductOther);

		$this->connect($this->userProducer);

		$eProducer = ProducerLib::getById($eContract['producer']['id'], Producer::getSelection());

		$cSubscriptionRequest = SubscriptionRequestLib::getWaitingByProducer($eProducer);

		$this->assertEquals(1, $cSubscriptionRequest->count(), 'l\'accueil du producteur ne lit pas la demande qui attend');

		$html = new SubscriptionRequestUi()->getProducer($cSubscriptionRequest);

		$this->assertEquals(
			[$eSubscription['id'], TRUE],
			[$cSubscriptionRequest->first()['subscription']['id'], $cSubscriptionRequest->first()['cContractProductOffered']->offsetExists($eProductOther['id'])],
			'la carte ne dit pas qui demande quelle formule'
		);
		$this->assertTrue(str_contains($html, 'subscriptionRequest:doAccept') and str_contains($html, SubscriptionRequestUi::urlRefuse($cSubscriptionRequest->first(), 'subscription')), 'la carte ne porte pas les deux gestes');

		$cProducer = new \Collection([$eProducer['id'] => $eProducer]);
		SubscriptionRequestLib::fillWaitingByProducers($cProducer);

		$this->assertEquals(1, $eProducer['requestsWaiting'], 'la carte de l\'AMAP ne compte pas la demande');

		$this->connect(self::USER);

		$this->assertFalse(str_contains(new SubscriptionRequestUi()->getProducer(SubscriptionRequestLib::getWaitingByProducer($eProducer)), 'subscriptionRequest:doAccept'), 'le bureau lit les gestes du producteur');

	}

	public function testTheDashboardFollowsTheChanges(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther] = $this->changeScene();

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->assertEquals(NULL, DashboardLib::load('amap-changes', $eStructure), 'sans changement en attente, le bloc se pose');

		\product\Product::model()->update($eProductOther, ['unit' => \product\UnitLib::getByFqn('kg')]);

		$eSubscriptionRequest = $this->requested($eSubscription, $eProductOther);

		// Le formulaire d'adhésion n'y change rien : le bloc ne dépend pas de l'écran des demandes.
		$this->setFeatures([]);

		$values = DashboardLib::load('amap-changes', $eStructure);

		// `?? []` : un bloc absent doit échouer sur l'assertion qui le nomme, pas en erreur de type dans `array_map()`.
		$this->assertEquals(
			[[$eSubscription['id'], $eContract['producer']['id'], $eSubscription['customer']['id'], $eContract['producer']['producer']['name'], $eSubscription['product']['name'], $eProductOther['name']]],
			array_map(fn(array $change) => [$change['subscription'], $change['producer'], $change['customer'], $change['producerName'], $change['productCurrent']['name'], $change['product']['name']], $values ?? []),
			'le bloc ne nomme pas la souscription, le producteur, l\'adhérent, la formule d\'avant et celle d\'après du changement qui attend'
		);

		$eSubscriptionLink = new Subscription([
			'id' => $eSubscription['id'],
			'contract' => new Contract(['producer' => new Producer(['id' => $eContract['producer']['id'], 'amap' => $eStructure])])
		]);

		$html = new DashboardUi()->render('amap-changes', $eStructure, $values);

		$this->assertTrue(
			str_contains($html, 'href="'.SubscriptionUi::urlCollectiveForCustomer($eSubscriptionLink, $eSubscription['customer']).'"'),
			'la ligne ne mène pas à la souscription ouverte depuis la fiche de l\'adhérent'
		);
		$this->assertEquals(1, preg_match('/'.preg_quote($eProductOther['name'], '/').'\x{A0}[0-9,]+\x{A0}kg/u', html_entity_decode(strip_tags($html), ENT_QUOTES)), 'le produit demandé perd son unité au tableau de bord');

		$this->connect($this->userEmployee);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doWithdraw', ['id' => $eSubscriptionRequest['id']]), 'témoin : le retrait est refusé');

		$this->assertEquals(NULL, DashboardLib::load('amap-changes', $eStructure), 'une demande retirée reste sur le tableau de bord');

	}

	/**
	 * Un changement de formule recopie les dates de l'ancienne souscription telles quelles (G10-01,
	 * voie b) : les bornes du contrat, comptées sur ce qui reste à prendre, ne les repèsent pas. Une
	 * souscription de 12 dates sur 14, changée à la cinquième, en garde 8, et l'accord passait sur
	 * `dates.minimum` quand le contrat en demandait 10 sur le restant.
	 */
	public function testAChangeKeepsTheDatesOfASubscriptionUnderTheMinimum(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->exactScene(TRUE);

		$this->assertEquals($this->datesOf($cDistribution, 0, 11), $this->datesBySubscription($eSubscription), 'témoin : la souscription ne retient pas les 12 premières dates');

		// Le délai par défaut ferme la demande après la troisième distribution, avant la cinquième.
		$this->tune($eContract, ['changeDelay' => 5]);

		$this->openFrom($eContract, $cDistribution, 4);

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->assertEquals($this->datesOf($cDistribution, 4, 11), $this->datesBySubscription($eSubscriptionNew), 'le changement à la cinquième date ne recopie pas les dates de l\'ancienne souscription');

	}

	/**
	 * La souscription signée avant que le contrat passe à « exactement 2 absences », donc 12 dates, sur
	 * ses 14 dates (le décor de 339744), change de formule : l'accord passe et recopie les 14 dates, le
	 * minimum d'absences ne les repesant pas.
	 *
	 * Le montant du brouillon suit le nombre de dates recopiées, 14 × 10 € = 140 €, et non la règle
	 * « dates au plus × prix » de la fiche du contrat, qui donnerait 12 × 10 € = 120 €. Le test fige ce que le
	 * code fait aujourd'hui, en attendant l'arbitrage.
	 */
	public function testAChangeKeepsTheDatesOfASubscriptionOverTheMaximum(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eSubscription, $eProductOther, $cDistribution] = $this->exactScene(FALSE);

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->assertEquals($this->datesOf($cDistribution, 0, 13), $this->datesBySubscription($eSubscriptionNew), 'le changement ne recopie pas les 14 dates de l\'ancienne souscription');

		$eSubscriptionNewRead = SubscriptionLib::getById($eSubscriptionNew['id']);

		SubscriptionDistributionLib::fillInContract($eSubscriptionNewRead, SubscriptionDistributionLib::getBySubscription($eSubscriptionNewRead));
		SubscriptionLib::fillAmounts($eSubscriptionNewRead, $eSubscriptionNewRead['keptInContract'], $eSubscriptionNewRead['absentInContract']);

		$this->assertEquals(14 * 10.0, $eSubscriptionNewRead['amount'], 'le montant du brouillon ne suit plus le nombre de dates recopiées : l\'arbitrage a-t-il changé la règle ?');

	}

	/**
	 * Le producteur a reporté sa livraison du sixième jeudi au huitième, puis l'adhérent change de
	 * formule : le jour quitté, qui ne s'offre plus à une souscription neuve, reste au contrat de qui
	 * l'avait, donc la nouvelle souscription le recopie, reporté au même jour, et le paie.
	 */
	public function testAChangeKeepsTheDayLeftByAPostponedDelivery(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene();

		$eDistribution = $this->nth($cDistribution, 5);
		$eDistributionHost = $this->nth($cDistribution, 7);

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/index:postponeDelivery', [
			'id' => $eContract['producer']['producer']['id'],
			'producer' => $eContract['producer']['id'],
			'distribution' => $eDistribution['id'],
			'postponedTo' => $eDistributionHost['id']
		], 'GET');

		DistributionHolderLib::postponeDelivery(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistributionHolder, ['postponedTo' => $eDistributionHost['id']], 'producer');

		$this->assertTrue(SubscriptionLib::getDistributionsOffered($eContract)->offsetExists($eDistribution['id']) === FALSE, 'témoin : le jour quitté s\'offre encore à une souscription neuve');

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);

		$this->signNew($eSubscriptionNew);

		$eSubscriptionDistributionLeft = SubscriptionDistribution::model()
			->select(['status', 'postponedTo'])
			->whereSubscription($eSubscriptionNew)
			->whereDistribution($eDistribution)
			->get();

		$this->assertEquals($this->datesOf($cDistribution, 0, 19), $this->datesBySubscription($eSubscriptionNew), 'la nouvelle souscription perd le jour quitté par le report du producteur');
		$this->assertEquals([SubscriptionDistribution::KEPT, $eDistributionHost['id']], [$eSubscriptionDistributionLeft['status'] ?? NULL, $eSubscriptionDistributionLeft['postponedTo']['id'] ?? NULL], 'le panier du jour quitté ne part pas au jour d\'accueil dans la nouvelle souscription');
		$this->assertEquals(20 * 10.0, $this->amountsOf($eSubscription, $eSubscriptionNew), 'le changement de formule ne fait plus payer le jour quitté');

	}

	/**
	 * Les fonctions de l'AMAP, posées sans `build()`, qui ne vérifierait que l'appartenance de chaque
	 * valeur à la liste : le décor veut un état des réglages, pas leur formulaire.
	 */
	private function setFeatures(array $features): void {

		$eConfiguration = ConfigurationLib::readByStructure($this->getStructure($this->amap));
		$eConfiguration['features'] = $features;
		ConfigurationLib::update($eConfiguration, ['features']);

		$this->forgetSeed();

	}

	/** La demande que l'adhérent pose depuis sa fiche, sur l'autre formule. */
	private function requested(Subscription $eSubscription, \product\Product $eProduct): SubscriptionRequest {

		$this->connect($this->userEmployee);

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProduct['id']]), 'témoin : la demande de l\'adhérent est refusée');

		return SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

	}

	/** La carte de la demande, sur la fiche de la souscription puis sur la page de l'AMAP chez le producteur (`changeCard()`). */
	private function changeCards(Contract $eContract, Subscription $eSubscription): array {

		return [
			$this->changeCard($this->producerPage($eSubscription)),
			$this->changeCard(new SubscriptionRequestUi()->getProducer(SubscriptionRequestLib::getWaitingByProducer($this->producer($eContract))))
		];

	}

	/** Ce que la carte dit à la place des chiffres, une chaîne vide quand elle les donne, et si elle propose d'accepter. */
	private function changeCard(string $html): array {

		$text = preg_match('/(Le contrat ne propose plus ce produit|Ce produit est désactivé|La dernière distribution de cette souscription est passée)\.( [A-Z][a-zé-]+-le [^.]+\.)?/u', $this->flatten($html), $match) ? $match[0] : '';

		return [$text, str_contains($html, 'subscriptionRequest:doAccept')];

	}

	/** Le refus que la fiche de l'adhérent prépare, connecté comme lui. */
	private function refused(Subscription $eSubscription): SubscriptionRequest {

		$this->connect($this->userEmployee);

		return $this->viewData('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id'])->eSubscriptionRequestRefused;

	}

	/** La demande qui attend, recalculée au jour de l'horloge. */
	private function waiting(Subscription $eSubscription): SubscriptionRequest {

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);
		SubscriptionRequestLib::prepareChange($eSubscriptionRequest);

		return $eSubscriptionRequest;

	}

	/** Le rang de la dernière distribution que la demande nomme. */
	private function ranksLast(SubscriptionRequest $eSubscriptionRequest, \Collection $cDistribution): int {
		return array_search($eSubscriptionRequest['eDistributionLast']['id'], $cDistribution->getIds(), TRUE);
	}

	/**
	 * La saison de 20 semaines réglée par la cagnotte, une autre formule à 10 €, et la souscription
	 * d'Agathe.
	 */
	private function changeScene(bool $schedule = FALSE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 20, privatePrice: 12.5);

		// Sans `build()`, qui ne vérifierait ici que l'appartenance de la valeur à son enum : le décor
		// veut un état du contrat, pas le formulaire des réglages. Sous l'échéancier, le contrat
		// pose des échéances le jour du 1er, du 7e et du 13e jeudi, dont la signature reporte le reste
		// dû ; la cagnotte n'en pose aucune.
		if($schedule) {
			$this->tune($eContract, ['paymentMode' => Contract::SCHEDULE, 'paymentDates' => [$this->getDeliveryDate($this->nth($cDistribution, 0)), $this->getDeliveryDate($this->nth($cDistribution, 6)), $this->getDeliveryDate($this->nth($cDistribution, 12))]]);
		} else {
			$eContract['paymentMode'] = Contract::WALLET;
			ContractLib::update($eContract, ['paymentMode']);
		}

		$eProductOther = $this->formula($eContract, 10.0);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		return [
			ContractLib::getById($eContract['id'], Contract::getSelection()),
			SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()),
			$this->inStructure($eProductOther['structure'], fn() => \product\ProductLib::getById($eProductOther['id'])),
			$cDistribution
		];

	}

	/**
	 * Un contrat de 14 distributions qui demande exactement 2 absences, donc 12 dates ni plus ni moins,
	 * sa formule à 10 €, et la souscription d'Agathe : sur les 12 premières dates quand `$exact` est
	 * vrai, sur les 14 quand le contrat ne fixait encore qu'un maximum de 2 absences et ne passe à
	 * « exactement 2 absences » qu'après la signature.
	 */
	private function exactScene(bool $exact): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 14, privatePrice: 11.0);

		// Sans `build()`, pour la raison écrite sur `changeScene()`.
		$eContract['paymentMode'] = Contract::WALLET;
		ContractLib::update($eContract, ['paymentMode']);

		// En déduction, seul régime qui connait le minimum.
		$this->tune($eContract, ['absence' => Contract::DEDUCT, 'absencesMax' => 2, 'absencesMin' => $exact ? 2 : NULL]);

		$eProductOther = $this->formula($eContract, 10.0);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee));

		$kept = $exact ? array_slice($cDistribution->getIds(), 0, 12) : $cDistribution->getIds();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution, $kept);

		if($exact === FALSE) {
			$this->tune($eContract, ['absencesMin' => 2]);
		}

		return [
			ContractLib::getById($eContract['id'], Contract::getSelection()),
			SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()),
			$this->inStructure($eProductOther['structure'], fn() => \product\ProductLib::getById($eProductOther['id'])),
			$cDistribution
		];

	}

	/** L'horloge juste après la clôture de la vente de ce rang : la première distribution ouverte est la suivante. */
	private function openFrom(Contract $eContract, \Collection $cDistribution, int $position): void {

		$eDistribution = $this->nth($cDistribution, $position - 1);
		$eShopDate = $eDistribution['shopDate'];
		$dueAt = SaleLib::getDueAt($eShopDate, ['saleDelay' => $eContract['saleDelay'], 'deadline' => $eContract->getDeadline($this->slotted($eDistribution))]);

		$this->setClock(new \DateTimeImmutable($dueAt)->modify('+1 minute')->format('Y-m-d H:i:s'));

	}

	/** La demande de l'adhérent acceptée par le producteur : le brouillon de la nouvelle souscription. */
	private function accepted(Subscription $eSubscription, \product\Product $eProduct): Subscription {

		$eSubscriptionRequest = $this->requested($eSubscription, $eProduct);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'témoin : l\'accord du producteur est refusé');

		$eSubscriptionRequest = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());

		return SubscriptionLib::getById($eSubscriptionRequest['subscriptionNew']['id'], Subscription::getSelection());

	}

	public function testThePaidSaleThatRefusesTheSignatureIsSaidToEachReader(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription, , $cDistribution, , $eSubscriptionNew] = $this->switchScene();

		$eDistribution = $this->nth($cDistribution, 12);

		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), $eDistribution);

		$readSales = fn() => SaleLib::getBySubscriptionAndDistributions($eSubscription, new \Collection([$eDistribution]));

		$this->assertEquals(1, $readSales()->count(), 'témoin : la date n\'a pas de vente');

		// Écrit en direct, comme `SaleCancelTest::pay()` : ce test n'éprouve que l'état réglé.
		\selling\Sale::model()->update($readSales()->first(), ['paymentStatus' => \selling\Sale::PAID]);

		foreach([
			$this->userEmployee => AlertUi::getBasketsByDate($readSales(), 'La souscription n\'est pas signée.'),
			$this->userProducer => AlertUi::getSalesByDate($readSales(), 'Régularisez-la d\'abord pour signer la souscription.')
		] as $user => $sentence) {

			$this->connect($user);

			$action = $this->executePageAction('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent());

			$this->assertEquals(\FailAction::class, get_class($action), 'la vente réglée ne refuse pas la signature');
			$this->assertEquals([['Subscription::sign.sales', $sentence]], array_map(
				fn(array $fail) => array_slice($fail, 0, 2),
				new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->format()
			), 'le refus demande à qui signe ce qu\'il ne peut pas faire');

		}

		$this->assertEquals(Subscription::DRAFT, SubscriptionLib::getById($eSubscriptionNew['id'], ['status'])['status'], 'la souscription est signée malgré la vente réglée');

	}

	/**
	 * La bascule : une absence au deuxième rang reportée au septième, une absence au neuvième, la
	 * demande acceptée le jour même, puis l'horloge juste après la naissance de la vente du troisième
	 * rang. La nouvelle formule part donc du quatrième.
	 */
	private function switchScene(bool $schedule = FALSE): array {

		[$eContract, $eSubscription, $eProductOther, $cDistribution] = $this->changeScene($schedule);

		$this->connect($this->userProducer);

		$this->absentAt($eSubscription, $this->nth($cDistribution, 1), $this->nth($cDistribution, 6));
		$this->absentAt($eSubscription, $this->nth($cDistribution, 8), new Distribution());

		$eSubscriptionNew = $this->accepted($eSubscription, $eProductOther);
		$eSubscriptionRequest = SubscriptionRequestLib::getAcceptedUnsignedBySubscription($eSubscription);

		$eDistribution = $this->nth($cDistribution, 2);
		$eShopDate = $eDistribution['shopDate'];
		$dueAt = SaleLib::getDueAt($eShopDate, ['saleDelay' => $eContract['saleDelay'], 'deadline' => $eContract->getDeadline($this->slotted($eDistribution))]);

		$this->setClock(new \DateTimeImmutable($dueAt)->modify('+1 minute')->format('Y-m-d H:i:s'));

		return [$eContract, SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $eProductOther, $cDistribution, $eSubscriptionRequest, $eSubscriptionNew];

	}

	/**
	 * Une absence sur cette date, reportée ou non. Sans `absent()` ni `build()` : le décor veut une
	 * absence posée, pas le compte des absences permises ni le déplacement des ventes, que ces tests
	 * ne jugent pas.
	 */
	private function absentAt(Subscription $eSubscription, Distribution $eDistribution, Distribution $eDistributionPostponed): void {

		$eSubscriptionDistribution = SubscriptionDistribution::model()
			->select(['id'])
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

		$eSubscriptionDistribution['status'] = SubscriptionDistribution::ABSENT;
		$eSubscriptionDistribution['postponedTo'] = $eDistributionPostponed;

		SubscriptionDistributionLib::update($eSubscriptionDistribution, ['status', 'postponedTo']);

	}

	/** Ce contrat reculé à la saison passée, sans `build()`, qui refuserait une période sans date tenue. */
	private function endSeason(Contract $eContract): void {
		$this->tune($eContract, ['startAt' => $this->day(-70), 'endAt' => $this->day(-7)]);
	}

	/**
	 * La suite de ce contrat, en brouillon : dupliqué sur les dates à venir de son producteur par le geste du
	 * producteur, l'original reculé à la saison passée (`Contract::isContinuation()`). L'adhérente de cette
	 * souscription a une adresse, sans laquelle la publication de la copie ne la préviendrait pas.
	 */
	private function continued(Contract $eContract, Subscription $eSubscription): Contract {

		\selling\Customer::model()->update($eSubscription['customer'], ['email' => 'zz.formule@example.org']);

		$this->connect($this->userProducer);

		$eContractRead = ContractLib::getByProducerAndId($this->producer($eContract), $eContract['id']);

		// Le compte que `doDuplicate` pose avant de construire la copie (`Contract::startAt.heldDates`).
		$eContractRead['producer']['holds'] = DistributionHolderLib::countUpcomingByProducer($eContractRead['producer']);

		$cDistributionHeld = DistributionHolderLib::getUpcomingByProducer($eContractRead['producer']);

		$eContractCopy = ContractLib::duplicate($eContractRead, NULL, [
			'startAt' => $this->getDeliveryDate($cDistributionHeld->first()),
			'endAt' => $this->getDeliveryDate($cDistributionHeld->last())
		]);

		$this->endSeason($eContract);

		return ContractLib::getByProducerAndId($this->producer($eContract), $eContractCopy['id']);

	}

	/** La résiliation par le producteur, la fin sur cette date. */
	private function cancelAt(Subscription $eSubscription, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $eDistribution['shopDate']['deliveryDate'],
			'canceledReason' => 'zzTest résiliation'
		]);

	}

	/**
	 * Ce que ces souscriptions doivent ensemble, avant tout règlement : le montant de chacune sur ses dates,
	 * compté comme le recalcul des échéances le compte (`SubscriptionDistributionLib::fillAmountsBySubscriptions()`).
	 */
	private function amountsOf(Subscription ...$subscriptions): float {

		$cSubscription = Subscription::model()
			->select(['id', 'unitPrice', 'number', 'paymentMode', 'invoicing', 'contract' => ['profile', 'absence', 'paymentMode', 'invoicing']])
			->whereId('IN', array_map(fn(Subscription $eSubscription) => $eSubscription['id'], $subscriptions))
			->getCollection(NULL, NULL, 'id');

		SubscriptionDistributionLib::fillAmountsBySubscriptions($cSubscription);

		return round($cSubscription->sum('amount'), 2);

	}

	/** La somme des échéances non réglées de cette souscription. */
	private function unpaidOf(Subscription $eSubscription): float {

		return round(SubscriptionPaymentLib::getBySubscription($eSubscription)->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] === NULL)->sum('amount'), 2);

	}

	/** Le refus de la signature, tel que le lit le compte connecté. */
	private function signMessage(Subscription $eSubscriptionNew): string {

		$action = $this->executePageAction('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent());

		return implode(' ', array_column($action->getFailWatch()->format(), 1));

	}

	/** La signature du brouillon par l'adhérent, consentements cochés. */
	private function signNew(Subscription $eSubscriptionNew): void {

		$this->connect($this->userEmployee);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()), 'témoin : la signature du brouillon de l\'accord est refusée');

	}

	/** Les dates de livraison de ces rangs, bornes comprises. */
	private function datesOf(\Collection $cDistribution, int $from, int $to): array {

		$dates = [];

		for($position = $from; $position <= $to; $position++) {
			$dates[] = $this->nth($cDistribution, $position)['shopDate']['deliveryDate'];
		}

		return $dates;

	}

	/** Les dates de livraison que porte la souscription, dans l'ordre. */
	private function datesBySubscription(Subscription $eSubscription): array {

		$dates = [];

		foreach(SubscriptionDistribution::model()->select(['distribution' => ['shopDate' => ['deliveryDate']]])->whereSubscription($eSubscription)->getCollection() as $eSubscriptionDistribution) {
			$dates[] = $eSubscriptionDistribution['distribution']['shopDate']['deliveryDate'];
		}

		sort($dates);

		return $dates;

	}

	private function statusAt(Subscription $eSubscription, Distribution $eDistribution): string {

		return SubscriptionDistribution::model()
			->select('status')
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get()['status'];

	}

	/** Les lignes de cagnotte de l'adhérent chez le producteur. */
	private function countWallets(Subscription $eSubscription): int {

		return \payment\Wallet::model()
			->whereCustomer(Subscription::model()->select(['customerProducer'])->whereId($eSubscription)->get()['customerProducer'])
			->count();

	}

	private function walletOf(\selling\Customer $eCustomer): ?float {

		return $this->inStructure($eCustomer['structure'], fn() => \selling\Customer::model()
			->select('wallet')
			->whereId($eCustomer)
			->get()['wallet']);

	}

	private function countOpenings(\selling\Customer $eCustomer): int {

		return \payment\Wallet::model()
			->whereCustomer($eCustomer)
			->whereSource(\payment\Wallet::INITIAL)
			->count();

	}

	private function amapOf(Subscription $eSubscription): \structure\Structure {
		return SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['contract']['producer']['amap'];
	}

	/** La demande que la fiche de l'adhérent prépare, sur la souscription relue. */
	private function prepared(Subscription $eSubscription): SubscriptionRequest {
		return SubscriptionRequestLib::getNewChange(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));
	}

	private function fqn(\ReloadAction $action): string {

		return new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action);

	}

	private function status(SubscriptionRequest $eSubscriptionRequest): string {

		return SubscriptionRequest::model()
			->select('status')
			->whereId($eSubscriptionRequest)
			->get()['status'];

	}

	/** Une quantité de la seconde ligne sur chaque distribution, pour une commande par date. */
	private function gridNumbers(Contract $eContract, \Collection $cDistribution): array {

		$eContractProduct = ContractProductLib::getByContract($eContract)->first();

		$number = [];

		foreach($cDistribution as $eDistribution) {
			$number[$eDistribution['id'].'_'.$eContractProduct['product']['id']] = '1';
		}

		return $number;

	}

	/** Le brouillon de l'accord, avec la demande que sa fiche lui pose (`$prepareFigures`). */
	private function changeDraft(Subscription $eSubscriptionNew): Subscription {

		$eSubscriptionNewRead = SubscriptionLib::getById($eSubscriptionNew['id'], Subscription::getSelection());

		SubscriptionLib::fillAmounts($eSubscriptionNewRead, 0, 0);
		SubscriptionLib::fillContractProducts(new \Collection([$eSubscriptionNewRead]));
		SubscriptionRequestLib::fillCancelWaitingBySubscriptions(new \Collection([$eSubscriptionNewRead['id'] => $eSubscriptionNewRead]));

		$eSubscriptionNewRead['eSubscriptionRequestChange'] = SubscriptionRequestLib::getAcceptedForSignature($eSubscriptionNewRead);
		SubscriptionLib::fillPlacesForSign($eSubscriptionNewRead['contract'], new \Collection([$eSubscriptionNewRead]));

		return $eSubscriptionNewRead;

	}

	/**
	 * Le changement retiré par la résiliation de l'ancienne souscription : le brouillon, ses dates, ses
	 * échéances et l'accord sont partis, la route du panneau ne trouve plus rien, et l'adhérente ne
	 * tient plus le contrat : sa nouvelle souscription ne se refuse plus pour cela.
	 */
	private function assertRemoved(Contract $eContract, Subscription $eSubscription, Subscription $eSubscriptionNew, \Collection $cDistribution): void {

		$this->assertTrue(SubscriptionLib::getById($eSubscriptionNew['id'], ['id'])->empty(), 'la résiliation laisse le brouillon du changement accepté');
		$this->assertEquals([[], []], [$this->datesBySubscription($eSubscriptionNew), $this->paymentsOf($eSubscriptionNew)], 'la résiliation laisse les dates ou les échéances du brouillon');
		$this->assertTrue(SubscriptionRequestLib::getAcceptedByNew($eSubscriptionNew, ['id'])->empty(), 'la résiliation laisse l\'accord du changement');
		$this->assertTrue(SubscriptionRequestLib::getAcceptedUnsignedBySubscription($eSubscription)->empty(), 'l\'ancienne souscription résiliée attend encore la signature d\'un changement');

		$this->connect($this->userEmployee);

		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/subscription:sign', ['id' => $eSubscriptionNew['id']], 'GET')[0], 'la route ouvre encore le panneau de signature du brouillon retiré');

		$this->assertTrue(SubscriptionLib::getHeldByContracts(new \Collection([$eContract]), new \Collection([$eSubscription['customer']]))->empty(), 'l\'adhérente tient encore le contrat après la résiliation');

		$kept = $cDistribution->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] > \Clock::date())->getIds();

		// Le contrat a pu fermer ses souscriptions depuis son début (`contract.subscribable`) : seul compte
		// ici qu'il ne se refuse plus pour un contrat tenu.
		$this->assertTrue(
			$this->executePage('amap/subscription:doCreate', $this->post($eContract, $eSubscription['customer'], $eSubscription['product'], $eSubscription['shopPoint'], $kept)) !== [\FailAction::class, 'Subscription::contract.held'],
			'l\'adhérente ne peut pas souscrire de nouveau au contrat après la résiliation'
		);

	}

	/** Les échéances de cette souscription, date et montant, dans l'ordre. */
	private function paymentsOf(Subscription $eSubscription): array {

		$payments = SubscriptionPaymentLib::getBySubscription($eSubscription)->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => [$eSubscriptionPayment['dueAt'], round((float)$eSubscriptionPayment['amount'], 2), $eSubscriptionPayment['paidAt']]);

		sort($payments);

		return $payments;

	}

	/**
	 * Un changement de formule accepté, en brouillon, sur le contrat des courses : une seconde formule
	 * du producteur des courses, un adhérent engagé sur la première, sa demande et l'accord. Tout se
	 * pose dans la transaction de la méthode, qu'aucun de ces gestes ne fait passer par le verrou de
	 * l'AMAP, que le processus à part peut donc tenir.
	 */
	private function raceChange(): Subscription {

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$eStructureAmap = $this->getStructure($this->raceAmap);
		$eContract = ContractLib::getById($this->raceContract, Contract::getSelection());
		$eStructureProducer = $eContract['producer']['producer'];

		$eContractProduct = ContractProductLib::getByContract($eContract)->first();

		$eProductOther = $this->product(10.0, $eStructureProducer);

		$this->offer($eContractProduct['catalog'], $eProductOther, $eStructureProducer);
		$this->line($eContract, $eProductOther, $eContractProduct['catalog']);

		$cDistribution = DistributionHolderLib::getUpcomingByProducer($this->producer($eContract))
			->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] <= $eContract['endAt']);

		$eCustomer = $this->customer($eStructureAmap, 'Zélie', new \user\User(), 'zzzelie-changement@example.org');

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eContractProduct['product'], $this->point($eStructureAmap), $cDistribution);

		$eSubscriptionRequest = SubscriptionRequestLib::getNewChange(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));
		$eSubscriptionRequest->build(SubscriptionRequestLib::getPropertiesCreate(), ['product' => $eProductOther['id']]);

		SubscriptionRequestLib::create($eSubscriptionRequest);

		$eSubscriptionRequest = $this->waiting($eSubscription);

		SubscriptionRequestLib::accept($eSubscriptionRequest);

		$eSubscriptionRequest = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], SubscriptionRequest::getSelection());

		return SubscriptionLib::getById($eSubscriptionRequest['subscriptionNew']['id'], Subscription::getSelection());

	}

	/** Ce que la page prépare pour le panneau de résiliation, ouvert du côté du producteur. */
	private function cancelPanelData(Subscription $eSubscription): \stdClass {

		$action = $this->executePageAction('amap/subscription:cancel', ['id' => $eSubscription['id']], 'GET');

		$this->assertTrue($action instanceof \ViewAction, 'témoin : le panneau de résiliation ne s\'ouvre pas');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Le panneau de signature tel que sa page le prépare. */
	private function signPanel(Subscription $eSubscription): string {

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('amap/subscription:sign', ['id' => $eSubscription['id']], 'GET'));

		return new SubscriptionUi()->sign($data->e, $data->counts, $data->placeFreeFrom)->body;

	}

}
?>
