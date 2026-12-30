<?php
namespace amap;

/**
 * Le retrait d'un adhérent de l'AMAP par le bureau. L'adhérent est un `selling\Customer` (R-04) et
 * son retrait le `status` de la fiche, mais quitter l'AMAP et quitter un contrat sont deux
 * décisions : le retrait termine l'adhésion et libère les permanences à venir, puis chaque
 * souscription signée garde ses paniers ou devient une demande d'annulation au producteur, qui
 * accepte ou refuse comme pour un changement de formule.
 */
class CustomerLib {

	/** Ce que devient une souscription au retrait de son adhérent (`Subscription::properties()`, `leave`). */
	public const LEAVE_KEEP = 'keep';
	public const LEAVE_CANCEL = 'cancel';

	/**
	 * Les jetons de la liste des adhérents, dans l'ordre de la rangée, chacun sous le paramètre de
	 * l'adresse qui le choisit et de la recherche qui le porte (`getForList()`, `countWithout()`). Les
	 * deux premiers ne se proposent qu'à une AMAP qui tient les adhésions (`getWithout()`).
	 */
	public const WITHOUT = ['membershipDue', 'withoutMembership', 'withoutContract', 'withoutAccount', 'withoutEmail'];

	public const WITHOUT_MEMBERSHIP = ['membershipDue', 'withoutMembership'];

	/**
	 * Ce que le panneau du retrait montre et que le retrait écrit, posé sur l'adhérent :
	 * - `eMembershipCurrent`, l'adhésion valide qui couvre aujourd'hui, que le retrait termine ce
	 *   jour, vide quand il n'y en a pas ;
	 * - `cMembershipDelete`, les adhésions à venir qui n'engagent encore aucun argent
	 *   (`Membership::acceptDelete()`), que le retrait supprime : laissées, elles s'empilent devant
	 *   celle que la personne prend à son retour ;
	 * - `cMembershipKeep`, les autres adhésions à venir, réglées ou facturées, que le retrait garde ;
	 * - `membershipRemaining`, ce qu'il devra encore à l'AMAP une fois sorti
	 *   (`MembershipLib::getRemainingAfterRetire()`) ;
	 * - `cVolunteerUpcoming`, les permanences à venir où il est inscrit, la plus proche en tête, que
	 *   le retrait libère toutes, les permanences passées restant comptées ;
	 * - `cSubscriptionRunning`, les souscriptions signées qui courent et dont il est le titulaire,
	 *   chacune avec son compte au jour du retrait et l'annulation qu'elle demanderait
	 *   (`SubscriptionLib::prepareLeave()`), et ses échéances encore à régler (`cSubscriptionPaymentDue`) ;
	 * - `cCustomerWallet`, ses cagnottes chez les producteurs, telles qu'il les lit dans Mon espace
	 *   (`WalletLib::getForHome()`).
	 *
	 * Une souscription qu'un changement signé a remplacée court jusqu'à la veille de la nouvelle, qui
	 * porte seule la suite du contrat.
	 */
	public static function prepareRetire(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): void {

		$today = \Clock::date();

		$cMembership = MembershipLib::getByCustomer($eCustomer);

		$cMembershipCurrent = $cMembership->find(fn(Membership $eMembership) => (
			$eMembership['status'] === Membership::VALID and
			$eMembership['startAt'] <= $today and
			$eMembership['endAt'] >= $today
		));

		$eCustomer['eMembershipCurrent'] = $cMembershipCurrent->empty() ? new Membership() : $cMembershipCurrent->first();

		$cMembershipUpcoming = $cMembership->find(fn(Membership $eMembership) => $eMembership['startAt'] > $today);

		$eCustomer['cMembershipDelete'] = $cMembershipUpcoming->find(fn(Membership $eMembership) => $eMembership->acceptDelete());
		$eCustomer['cMembershipKeep'] = $cMembershipUpcoming->find(fn(Membership $eMembership) => $eMembership->acceptDelete() === FALSE);
		$eCustomer['membershipRemaining'] = MembershipLib::getRemainingAfterRetire($eCustomer, $eCustomer['cMembershipDelete']);

		$eCustomer['cVolunteerUpcoming'] = VolunteerLib::getUpcomingByCustomer($eStructureAmap, $eCustomer);

		VolunteerLib::fillWithdrawalAnnounced($eStructureAmap, $eCustomer['cVolunteerUpcoming']);

		$cSubscription = SubscriptionLib::getByAmapAndCustomer($eStructureAmap, $eCustomer);

		$subscriptionsReplaced = SubscriptionRequestLib::getSubscriptionsReplaced($cSubscription);

		// Le retrait ne décide que des souscriptions dont l'adhérent est titulaire. Second adhérent, il
		// garde l'accès que la souscription d'un autre lui donne, comme un retiré garde ses contrats
		// en cours (H7) : c'est au titulaire de la garder ou de l'annuler.
		$cSubscriptionRunning = $cSubscription->find(fn(Subscription $eSubscription) => (
			$eSubscription['status'] === Subscription::SIGNED and
			SubscriptionLib::isRunning($eSubscription) and
			$eSubscription['customer']->is($eCustomer) and
			in_array($eSubscription['id'], $subscriptionsReplaced, TRUE) === FALSE
		));

		SubscriptionLib::prepareLeave($cSubscriptionRunning);

		$cSubscriptionPayment = PaymentDueLib::getScheduled($cSubscriptionRunning)->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isRemaining());

		foreach($cSubscriptionRunning as $eSubscription) {
			$eSubscription['cSubscriptionPaymentDue'] = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription));
		}

		$eCustomer['cSubscriptionRunning'] = $cSubscriptionRunning;

		$eCustomer['cCustomerWallet'] = WalletLib::getForHome(
			$cSubscriptionRunning, $eCustomer, new \selling\Customer(),
			$cSubscription->find(fn(Subscription $eSubscription) => $eSubscription->isEngaged() and $cSubscriptionRunning->offsetExists($eSubscription['id']) === FALSE),
			withRemaining: TRUE
		);

	}

	/**
	 * Le retrait, sur ce que `prepareRetire()` a posé : le choix de chaque souscription se construit
	 * depuis le formulaire (`leave[<souscription>]`), l'adhésion se termine aujourd'hui par son
	 * propre `build()`, et une adhésion à venir que personne n'a payée est supprimée
	 * (`MembershipLib::deleteUnpaid()`). Tout s'écrit en une transaction, et les courriels partent après
	 * elle : la demande d'annulation au producteur toujours, puisqu'il doit y répondre, une annonce par
	 * permanence libérée, chacune selon sa propre règle (`VolunteerLib::notifyWithdrawal()`), et le
	 * courriel à l'adhérent quand le bureau le demande.
	 *
	 * La fiche se relit sous verrou en tête de la transaction : deux retraits envoyés ensemble
	 * passeraient tous les deux la porte de la page, et le second ne trouve plus rien à retirer. Les
	 * souscriptions à annuler se verrouillent ensuite (`SubscriptionRequestLib::lockForRequest()`),
	 * toutes avant la première écriture : une annulation refusée arrête le retrait sans rien avoir
	 * écrit, et le fail qu'elle lève arrête l'appelant.
	 *
	 * Rend `FALSE` quand rien n'a été écrit, la fiche déjà sortie (`retire.retired`) ou une annulation refusée.
	 */
	public static function retire(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer, array $input, bool $notify): bool {

		$fw = new \FailWatch();

		if(self::writeRetire($eStructureAmap, $eCustomer, $input, $notify)) {
			return TRUE;
		}

		if($fw->ok()) {
			\Fail::log('amap\Customer::retire.retired');
		}

		return FALSE;

	}

	/** L'écriture du retrait, qui rend `FALSE` sans refus quand un autre geste a déjà sorti l'adhérent. */
	private static function writeRetire(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer, array $input, bool $notify): bool {

		$eCustomer->expects(['eMembershipCurrent', 'cMembershipDelete', 'cVolunteerUpcoming', 'cSubscriptionRunning']);

		$fw = new \FailWatch();

		foreach($eCustomer['cSubscriptionRunning'] as $eSubscription) {
			$eSubscription->buildIndex(['leave'], $input, $eSubscription['id']);
		}

		$eMembership = $eCustomer['eMembershipCurrent'];

		// La date de début se reconstruit telle quelle : la fin se vérifie contre elle (`consistency`).
		if($eMembership->notEmpty()) {
			$eMembership->build(['startAt', 'endAt'], ['startAt' => $eMembership['startAt'], 'endAt' => \Clock::date()]);
		}

		// Le retrait n'a qu'un état d'arrivée, que le `build()` reçoit de lui et non du formulaire.
		$eCustomer->build(['status'], ['status' => \selling\Customer::INACTIVE]);

		$fw->validate();

		$cSubscriptionRequestCancel = new \Collection();

		foreach($eCustomer['cSubscriptionRunning'] as $eSubscription) {

			if($eSubscription['leave'] === self::LEAVE_CANCEL) {
				$cSubscriptionRequestCancel[] = $eSubscription['eSubscriptionRequestCancel'];
			}

		}

		// Relues avec le poste et sa date, que l'annonce lit après la transaction, quand la ligne
		// supprimée ne se lit plus.
		$cVolunteer = VolunteerLib::getByIds($eCustomer['cVolunteerUpcoming']->getIds(), [
			'id',
			'duty' => ['name', 'distribution' => ['amap', 'shopDate' => ['deliveryDate']]]
		]);

		\selling\Customer::model()->beginTransaction();

			$eCustomerLocked = \selling\Customer::model()
				->select(['status'])
				->whereId($eCustomer['id'])
				->getForUpdate();

			if($eCustomerLocked['status'] !== \selling\Customer::ACTIVE) {
				\selling\Customer::model()->commit();
				return FALSE;
			}

			foreach($cSubscriptionRequestCancel as $eSubscriptionRequest) {

				if(SubscriptionRequestLib::lockForRequest($eSubscriptionRequest) === FALSE) {
					\selling\Customer::model()->commit();
					return FALSE;
				}

			}

			foreach($cSubscriptionRequestCancel as $eSubscriptionRequest) {
				SubscriptionRequestLib::createCancel($eSubscriptionRequest, SubscriptionRequest::CUSTOMER);
			}

			if($eMembership->notEmpty()) {
				MembershipLib::update($eMembership, ['endAt']);
			}

			MembershipLib::deleteUnpaid($eCustomer['cMembershipDelete']);

			foreach($cVolunteer as $eVolunteer) {
				VolunteerLib::delete($eVolunteer);
			}

			// Qui n'est plus adhérent ne suit plus un producteur : la désignation ne survit pas au lien qui
			// la porte, et rien en base ne la rattraperait, `amapReferent` ne portant ni structure ni statut.
			ReferentLib::deleteByUserAndAmap($eCustomer['user'], $eStructureAmap);

			\selling\CustomerLib::update($eCustomer, ['status']);

		\selling\Customer::model()->commit();

		foreach($cSubscriptionRequestCancel as $eSubscriptionRequest) {
			SubscriptionRequestLib::notifyCreated($eSubscriptionRequest);
		}

		foreach($cVolunteer as $eVolunteer) {
			VolunteerLib::notifyWithdrawal($eVolunteer);
		}

		// Le nombre de courriels remis reste sur la fiche, où les tests le lisent : en dev, `SendLib`
		// n'écrit aucune ligne pour une adresse hors de `MailSetting::$devSendOnly`.
		$eCustomer['notified'] = $notify ? self::notifyRetired($eStructureAmap, $eCustomer) : 0;

		return TRUE;

	}

	/**
	 * Le partage d'une sélection de la liste entre ceux qui sortent et ceux qui restent, pour le panneau
	 * comme pour l'écriture. Sort qui n'a aucun contrat en cours, la règle de la colonne Contrats
	 * (`SubscriptionLib::fillRunningForCustomers()`), lue en une requête pour toute la sélection ; chaque
	 * sortant est ensuite préparé comme pour un seul (`prepareRetire()`). Celui qui a malgré tout une
	 * souscription à garder ou annuler, chez un producteur qui ne livre plus l'AMAP, reste : il sort
	 * depuis sa fiche, où elle se tranche.
	 *
	 * Rend `[sortants, restants]`, dans l'ordre de la sélection.
	 */
	public static function prepareRetireCollection(\structure\Structure $eStructureAmap, \Collection $cCustomer): array {

		SubscriptionLib::fillRunningForCustomers($cCustomer, SubscriptionLib::getRunningByAmapAndCustomers($eStructureAmap, $cCustomer));

		$cCustomerRetire = new \Collection();
		$cCustomerStay = new \Collection();

		foreach($cCustomer as $eCustomer) {

			if($eCustomer['contracts'] === 0) {

				self::prepareRetire($eStructureAmap, $eCustomer);

				if($eCustomer['cSubscriptionRunning']->empty()) {
					$cCustomerRetire[] = $eCustomer;
					continue;
				}

			}

			$cCustomerStay[] = $eCustomer;

		}

		return [$cCustomerRetire, $cCustomerStay];

	}

	/**
	 * La sortie de plusieurs adhérents, sur les sortants de `prepareRetireCollection()` relus au POST :
	 * chacun sort comme un seul (`writeRetire()`), sans souscription à trancher, donc sans rien lire du
	 * formulaire. Rend le nombre d'adhérents sortis, sans ceux qu'un autre geste a sortis entre-temps.
	 */
	public static function retireCollection(\structure\Structure $eStructureAmap, \Collection $cCustomerRetire, bool $notify): int {

		$retired = 0;

		foreach($cCustomerRetire as $eCustomer) {

			if(self::writeRetire($eStructureAmap, $eCustomer, [], $notify)) {
				$retired++;
			}

		}

		return $retired;

	}

	/**
	 * La réintégration d'un retiré : la fiche reparaît parmi les adhérents, et rien de ce que le retrait
	 * a terminé ne revient, ni l'adhésion, ni les permanences, ni les souscriptions annulées. Le geste n'a
	 * qu'un état d'arrivée, que le `build()` reçoit donc de lui et non du formulaire.
	 *
	 * Les annulations que le retrait a demandées et que le producteur n'a pas encore tranchées se
	 * retirent dans la même transaction : il n'a plus rien à accepter. Celles qu'il a acceptées, ou que
	 * le bureau a déduites, ne se défont pas, et leurs souscriptions restent résiliées. Rend le nombre
	 * de souscriptions résiliées sur un contrat qui court encore, que le message de la page dit.
	 *
	 * Le bureau choisit de prévenir l'adhérent (`$notify`), comme à sa sortie. Une fiche qu'un autre geste a réintégrée
	 * entre-temps ne change pas, et personne n'est prévenu une seconde fois.
	 *
	 * L'AMAP se verrouille d'abord (`DistributionLib::lockAmap()`), comme pour l'accord du producteur :
	 * un accord envoyé en même temps passe après le retrait, et trouve la demande retirée
	 * (`SubscriptionRequestLib::lockForAnswer()`).
	 */
	public static function restore(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer, bool $notify): int {

		$fw = new \FailWatch();

		$eCustomer->build(['status'], ['status' => \selling\Customer::ACTIVE]);

		$fw->validate();

		$eCustomer['notified'] = 0;

		\selling\Customer::model()->beginTransaction();

			DistributionLib::lockAmap($eStructureAmap);

			$eCustomerLocked = \selling\Customer::model()
				->select(['status'])
				->whereId($eCustomer['id'])
				->getForUpdate();

			if($eCustomerLocked['status'] !== \selling\Customer::INACTIVE) {
				\selling\Customer::model()->commit();
				return 0;
			}

			$cSubscription = SubscriptionLib::getByAmapAndCustomer($eStructureAmap, $eCustomer)->find(fn(Subscription $eSubscription) => $eSubscription['customer']->is($eCustomer));

			SubscriptionRequestLib::withdrawCancelBySubscriptions($cSubscription);

			\selling\CustomerLib::update($eCustomer, ['status']);

		\selling\Customer::model()->commit();

		self::fillRestored($eCustomer, $cSubscription);

		if($notify) {
			$eCustomer['notified'] = self::notifyRestored($eStructureAmap, $eCustomer);
		}

		return $eCustomer['cSubscriptionCanceled']->count();

	}

	/** Ce que le panneau de la réintégration dit de la cotisation abandonnée (`membershipDropped`, `MembershipLib::fillPaymentForCustomers()`). */
	public static function prepareRestore(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): void {

		$eConfiguration = $eStructureAmap->conf(Configuration::class);

		if($eConfiguration->hasFeature('membership')) {
			$cCustomer = new \Collection([$eCustomer['id'] => $eCustomer]);
			MembershipLib::fillForCustomers($eStructureAmap, $cCustomer);
			MembershipLib::fillPaymentForCustomers($eStructureAmap, $cCustomer, $eConfiguration);
		} else {
			$eCustomer['membershipDropped'] = 0.0;
		}

	}

	/**
	 * Les souscriptions que l'adhérent réintégré garde (`cSubscriptionContinued`) et celles qu'une résiliation a
	 * arrêtées sur un contrat qui court encore (`cSubscriptionCanceled`), dont les derniers paniers peuvent être à venir
	 * (`stillServed`). Un contrat qu'une autre de ses souscriptions porte encore n'est pas arrêté, et celle qu'un
	 * changement signé a remplacée n'est pas gardée, comme au retrait (`prepareRetire()`).
	 */
	private static function fillRestored(\selling\Customer $eCustomer, \Collection $cSubscription): void {

		$subscriptionsReplaced = SubscriptionRequestLib::getSubscriptionsReplaced($cSubscription);

		$eCustomer['cSubscriptionContinued'] = $cSubscription->find(fn(Subscription $eSubscription) => (
			$eSubscription['status'] === Subscription::SIGNED and
			SubscriptionLib::isRunning($eSubscription) and
			in_array($eSubscription['id'], $subscriptionsReplaced, TRUE) === FALSE
		));

		$contracts = $eCustomer['cSubscriptionContinued']->getColumnCollection('contract')->getIds();

		$eCustomer['cSubscriptionCanceled'] = $cSubscription->find(fn(Subscription $eSubscription) => (
			$eSubscription['status'] === Subscription::CANCELED and
			$eSubscription['contract']['endAt'] >= \Clock::date() and
			in_array($eSubscription['contract']['id'], $contracts, TRUE) === FALSE
		));

		foreach($eCustomer['cSubscriptionCanceled'] as $eSubscription) {
			$eSubscription['stillServed'] = SubscriptionLib::isRunning($eSubscription);
		}

	}

	/** La fiche d'un producteur que porte une souscription, quel qu'en soit l'état. */
	public static function hasContractAsProducer(\selling\Customer $eCustomer): bool {

		return Subscription::model()
			->whereCustomerProducer($eCustomer)
			->exists();

	}

	/**
	 * La fiche d'un adhérent que nomme une ligne de l'AMAP, passée ou en cours. Une dispense de
	 * permanence, un rappel coupé ou un lien vers la fiche d'un producteur n'en sont pas : ce sont des
	 * réglages de la fiche, sans objet une fois qu'elle n'existe plus.
	 */
	public static function hasHistory(\selling\Customer $eCustomer): bool {

		return (
			Membership::model()
				->whereCustomer($eCustomer)
				->exists() or
			Subscription::model()
				->whereCustomer($eCustomer)
				->exists() or
			Subscription::model()
				->whereCustomerSecond($eCustomer)
				->exists() or
			SubscriptionInvitation::model()
				->whereCustomer($eCustomer)
				->exists() or
			MembershipRequest::model()
				->whereCustomer($eCustomer)
				->exists() or
			ContractWaiting::model()
				->whereCustomer($eCustomer)
				->exists() or
			Volunteer::model()
				->whereCustomer($eCustomer)
				->exists()
		);

	}

	/**
	 * La porte des écrans de l'adhérent, que chacune de leurs routes pèse sur le collectif de son
	 * adresse avant d'en lire quoi que ce soit.
	 *
	 * Un collectif fermé ne prend plus de souscription (`Contract::acceptNewSubscription()`), mais ce
	 * qui y court se sert jusqu'au bout de sa saison : l'adhérent qui y tient encore une souscription
	 * garde ses écrans pour la suivre, les autres n'y entrent plus. Courir se lit par
	 * `SubscriptionLib::isRunning()`, brouillon compris : le lien d'une invitation à re-souscrire
	 * reçue avant la fermeture mène encore à la fiche de son brouillon, qui dit pourquoi il ne se
	 * signe plus.
	 *
	 * L'adhérent se donne par son compte. La fiche d'un compte ne se lit que pour un collectif fermé,
	 * seul cas où elle décide.
	 *
	 * Qui ne passe pas la porte est mené à la page du collectif fermé (`HomeUi::urlClosed()`), qui dit
	 * pourquoi au lieu d'une page introuvable, en 302 : la même adresse s'ouvre à un autre compte du même
	 * navigateur qui y suit une souscription, et un 301 y resterait.
	 */
	public static function acceptSpace(\structure\Structure $eStructureAmap, \user\User $eUser): bool {

		$eStructureAmap->expects(['status']);

		if($eStructureAmap->active()) {
			return TRUE;
		}

		return self::acceptSpaceForCustomer($eStructureAmap, \selling\CustomerLib::getByUserAndStructure($eUser, $eStructureAmap));

	}

	/**
	 * La même porte, pour une route qui connaît l'adhérent par sa fiche sans connexion (le pied d'un
	 * rappel).
	 */
	public static function acceptSpaceForCustomer(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): bool {

		$eStructureAmap->expects(['status']);

		if($eStructureAmap->active()) {
			return TRUE;
		}

		if($eCustomer->empty()) {
			return FALSE;
		}

		return SubscriptionLib::getRunningByAmapAndCustomer($eStructureAmap, $eCustomer)
			->find(fn(Subscription $eSubscription) => SubscriptionLib::isRunning($eSubscription))
			->notEmpty();

	}

	/**
	 * Les fiches de ces adhérents qui passent la porte de leur AMAP (`acceptSpaceForCustomer()`), pour
	 * l'espace client, qui ne montre pas la carte d'une AMAP fermée où l'adhérent n'a plus rien. Le
	 * statut des AMAP se lit en une requête ; la porte ne se joue que pour une AMAP fermée, où elle
	 * coûte une lecture par fiche, sur ce qui est l'exception.
	 */
	public static function acceptSpaceForCustomers(\Collection $cCustomer): \Collection {

		if($cCustomer->empty()) {
			return $cCustomer;
		}

		$cStructureAmap = \structure\Structure::model()
			->select(['id', 'type', 'status'])
			->whereId('IN', $cCustomer->getColumnCollection('structure'))
			->getCollection(index: 'id');

		return $cCustomer->find(fn(\selling\Customer $eCustomer) => self::acceptSpaceForCustomer($cStructureAmap[$eCustomer['structure']['id']], $eCustomer));

	}

	/**
	 * Les onglets de l'espace d'adhérent du compte connecté, dans leur ordre, sous la porte de leurs
	 * routes : une fiche active qui passe `acceptSpaceForCustomer()`, puis les permanences et l'adhésion
	 * selon ce que l'AMAP tient (`HomeUi::urlSpace()`). Le retiré garde son seul tableau de bord,
	 * réduit à ce qu'il doit encore, où les autres adresses de l'espace le ramènent (`page/home.p.php`).
	 *
	 * ⚠️ La fiche est celle du compte connecté, lue ici, jamais une fiche chargée par la page : sur une
	 * route du bureau, `$data->eCustomer` désigne l'adhérent que le bureau gère, et son espace
	 * entrerait au menu de qui le regarde.
	 */
	public static function getSpace(\structure\Structure $eStructureAmap): array {

		$eCustomer = \selling\CustomerLib::getByUserAndStructure(\user\ConnectionLib::getOnline(), $eStructureAmap);

		if(
			$eCustomer->empty() or
			self::acceptSpaceForCustomer($eStructureAmap, $eCustomer) === FALSE
		) {
			return [];
		}

		if($eCustomer->acceptAmapRetired()) {
			return ['home'];
		}

		if($eCustomer->acceptAmapHome() === FALSE) {
			return [];
		}

		$eConfiguration = $eStructureAmap->conf(Configuration::class);

		$pages = ['home', 'distribution', 'contract', 'payment'];

		if($eConfiguration->hasFeature('duties')) {
			$pages[] = 'duty';
		}

		// La charte se lit dans l'onglet Adhésion, avec la cotisation : une AMAP qui n'a ni l'une ni l'autre
		// n'a pas l'onglet.
		if($eConfiguration->hasFeature('membership') or $eConfiguration->hasCharter()) {
			$pages[] = 'membership';
		}

		$pages[] = 'discover';

		return $pages;

	}

	/** La porte des écrans de l'adhérent, dont le refus mène à la page du collectif fermé. */
	public static function validateSpace(\structure\Structure $eStructureAmap, \user\User $eUser): void {

		if(self::acceptSpace($eStructureAmap, $eUser) === FALSE) {
			self::redirectClosed($eStructureAmap);
		}

	}

	public static function validateSpaceForCustomer(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): void {

		if(self::acceptSpaceForCustomer($eStructureAmap, $eCustomer) === FALSE) {
			self::redirectClosed($eStructureAmap);
		}

	}

	public static function redirectClosed(\structure\Structure $eStructureAmap): never {
		throw new \RedirectAction(HomeUi::urlClosed($eStructureAmap), httpStatus: 'HTTP/1.1 302 Found');
	}

	/**
	 * La fiche du compte dans l'AMAP, après l'y avoir fait entrer quand le bureau a accepté sa demande
	 * et qu'il n'est pas encore passé par l'entrée (`page/membershipRequest.p.php`) : un lien d'e-mail
	 * ou un favori mène aussi bien à une autre adresse de l'espace, qui fait alors le même geste.
	 * Vide pour un compte qui n'a ni fiche ni demande acceptée dans l'AMAP.
	 */
	public static function getOrEnter(\structure\Structure $eStructureAmap, \user\User $eUser): \selling\Customer {

		$eCustomer = \selling\CustomerLib::getByUserAndStructure($eUser, $eStructureAmap);

		if($eCustomer->notEmpty()) {
			return $eCustomer;
		}

		MembershipRequestLib::enter($eStructureAmap, $eUser);

		return \selling\CustomerLib::getByUserAndStructure($eUser, $eStructureAmap);

	}

	/**
	 * L'invitation d'adhérent que le bureau a envoyée à l'adresse de ce compte et qui attend encore sa
	 * réponse, vide s'il n'y en a pas. C'est l'autre chemin d'entrée que la demande acceptée
	 * (`getOrEnter()`) : l'accepter reste le geste de la personne, sur la page de l'invitation.
	 */
	public static function getInviteByUser(\structure\Structure $eStructureAmap, \user\User $eUser): \structure\Invite {

		$cInvite = \structure\InviteLib::getValidByUser($eUser)->find(fn(\structure\Invite $eInvite) => (
			$eInvite['type'] === \structure\Invite::CUSTOMER and
			$eInvite['structure']->is($eStructureAmap)
		));

		return $cInvite->empty() ? new \structure\Invite() : $cInvite->first();

	}

	/**
	 * Ce que la liste des adhérents actifs montre de chacun, hors adhésion : ses contrats qui courent,
	 * ses absences à venir et, quand l'AMAP en tient, sa prochaine permanence.
	 */
	public static function fillForList(\structure\Structure $eStructure, \Collection $cCustomer): void {

		$cSubscription = SubscriptionLib::getRunningByAmapAndCustomers($eStructure, $cCustomer);

		SubscriptionLib::fillRunningForCustomers($cCustomer, $cSubscription);
		SubscriptionDistributionLib::fillAbsentForCustomers($cCustomer, $cSubscription);

		// `dutyExempt` reste NULL quand l'AMAP ne tient pas les permanences : la roue n'a alors aucune dispense à poser.
		if($eStructure->conf(Configuration::class)->hasFeature('duties')) {
			VolunteerLib::fillNextForCustomers($eStructure, $cCustomer);
			DutyExemptionLib::fillForCustomers($eStructure, $cCustomer);
		} else {
			$cCustomer->setColumn('dutyExempt', NULL);
		}

	}

	/** Vrai quand l'adhérent de la requête qui cite, sous l'alias `m1`, a une adhésion qui couvre le jour ou commence après. */
	private static function getCoveringSql(\structure\Structure $eStructure): \Sql {

		return MembershipLib::whereCovering(new MembershipModel(), $eStructure, \Clock::date())
			->whereCustomer(new \Sql('m1.id'))
			->existsSql();

	}

	/**
	 * La page de la liste des adhérents, sous sa recherche et ses jetons (`WITHOUT`), qui se cumulent :
	 * le nom et `withoutAccount` sont ceux de `selling\CustomerLib::getByStructure()`, l'adhésion,
	 * l'adresse et le contrat se posent ici.
	 */
	public static function getForList(\structure\Structure $eStructure, int $page, \Search $search): \Collection {

		\selling\Customer::model()
			->where(fn() => MembershipLib::getDueSql($eStructure), if: $search->get('membershipDue'))
			->where(fn() => new \Sql('NOT '.self::getCoveringSql($eStructure)), if: $search->get('withoutMembership'))
			->whereEmail(NULL, if: $search->get('withoutEmail'))
			->where(fn() => new \Sql('NOT '.self::getRunningSql($eStructure)), if: $search->get('withoutContract'));

		return \selling\CustomerLib::getByStructure($eStructure, selectInvite: TRUE, page: $page, search: $search);

	}

	/** Les jetons de la rangée, sans ceux des adhésions quand l'AMAP n'en tient pas. */
	public static function getWithout(bool $membership): array {
		return $membership ? self::WITHOUT : array_values(array_diff(self::WITHOUT, self::WITHOUT_MEMBERSHIP));
	}

	/**
	 * Combien d'adhérents actifs chaque jeton de la liste garde, sous les clés de `getWithout()`, dans
	 * l'ordre de la rangée, en une requête. Les jetons se recoupent, et la recherche par nom ne les
	 * change pas : ils comptent parmi tous les adhérents de l'AMAP.
	 */
	public static function countWithout(\structure\Structure $eStructure, bool $membership = TRUE): array {

		$filters = self::getWithout($membership);

		$select = [
			'withoutContract' => new \Sql('SUM(NOT '.self::getRunningSql($eStructure).')', 'int'),
			'withoutAccount' => new \Sql('SUM(m1.user IS NULL)', 'int'),
			'withoutEmail' => new \Sql('SUM(m1.email IS NULL)', 'int')
		];

		if($membership) {
			$select['membershipDue'] = new \Sql('SUM('.MembershipLib::getDueSql($eStructure).')', 'int');
			$select['withoutMembership'] = new \Sql('SUM(NOT '.self::getCoveringSql($eStructure).')', 'int');
		}

		$eCustomer = \selling\Customer::model()
			->select($select)
			->whereStructure($eStructure)
			->whereStatus(\selling\Customer::ACTIVE)
			->whereMergedTo(NULL)
			->get();

		// Sans adhérent, `SUM()` rend `NULL`.
		return array_map(fn(?int $count) => $count ?? 0, $eCustomer->extracts($filters));

	}

	/**
	 * Vrai quand l'adhérent de la requête qui cite, sous l'alias `m1`, tient un contrat qui court, comme
	 * porteur ou comme second adhérent : la règle de la colonne Contrats (`SubscriptionLib::whereRunning()`).
	 */
	private static function getRunningSql(\structure\Structure $eStructure): \Sql {

		return SubscriptionLib::whereRunning(new SubscriptionModel(), $eStructure, 't1.id')
			->or(
				fn() => $this->whereCustomer(new \Sql('m1.id')),
				fn() => $this->whereCustomerSecond(new \Sql('m1.id'))
			)
			->existsSql('t');

	}

	/**
	 * Les colonnes facultatives de la liste des adhérents qu'au moins une ligne de la page remplit,
	 * sous les clés que lit `CustomerUi::getList()` : une colonne que personne ne remplit ne
	 * s'affiche pas. Le compte porte sur la page affichée, paginée et filtrée par la recherche, donc
	 * le jeu de colonnes peut changer d'une page à l'autre.
	 *
	 * `$membership` et `$duties` disent si la fonctionnalité est active : la page ne pose
	 * `eMembership`, `eMembershipNext` et `eVolunteerNext` que sous elle. `$payment` dit que la page a
	 * lu le règlement (`MembershipLib::fillPaymentForCustomers()`), ce que seule fait la liste des
	 * adhérents : il pose trois colonnes, Règlement, Moyen et Reste dû.
	 */
	public static function getColumnsFilled(\Collection $cCustomer, bool $membership, bool $duties, bool $payment = FALSE): array {

		$columns = [];

		if(
			$membership and
			$cCustomer->contains(fn(\selling\Customer $eCustomer) => (
				$eCustomer['eMembership']->notEmpty() or
				$eCustomer['eMembershipNext']->notEmpty()
			))
		) {
			$columns[] = 'membership';
		}

		if($payment) {
			array_push($columns, ...self::getColumnsPayment($cCustomer));
		}

		if($cCustomer->contains(fn(\selling\Customer $eCustomer) => $eCustomer['contracts'] > 0)) {
			$columns[] = 'contracts';
		}

		if(
			$duties and
			$cCustomer->contains(fn(\selling\Customer $eCustomer) => $eCustomer['eVolunteerNext']->notEmpty())
		) {
			$columns[] = 'duties';
		}

		if($cCustomer->contains(fn(\selling\Customer $eCustomer) => $eCustomer['cDistributionAbsent']->notEmpty())) {
			$columns[] = 'absences';
		}

		return $columns;

	}

	/**
	 * Les colonnes du règlement que la page remplit, les seules de l'onglet « Anciens adhérents » : elles
	 * n'y paraissent que pour qui doit encore une cotisation (`MembershipLib::fillPaymentForCustomers()`).
	 */
	public static function getColumnsPayment(\Collection $cCustomer): array {

		$columns = [];

		if($cCustomer->contains(fn(\selling\Customer $eCustomer) => $eCustomer['membershipPayment'] !== NULL)) {
			$columns[] = 'payment';
		}

		if($cCustomer->contains(fn(\selling\Customer $eCustomer) => $eCustomer['cMembershipMethod']->notEmpty())) {
			$columns[] = 'method';
		}

		if($cCustomer->contains(fn(\selling\Customer $eCustomer) => $eCustomer['cMembershipDue']->notEmpty())) {
			$columns[] = 'remaining';
		}

		return $columns;

	}

	/**
	 * L'AMAP des adhérents qu'un geste de la liste a sélectionnés : une seule, et pas plus d'adhérents
	 * qu'une page de la liste n'en montre (`selling\CustomerLib::NUMBER`). Un POST forgé qui mêlerait
	 * deux AMAP, ou listerait tout le collectif, s'arrête là.
	 */
	public static function validateCollection(\Collection $cCustomer): \structure\Structure {

		if(
			$cCustomer->count() > \selling\CustomerLib::NUMBER or
			$cCustomer->getColumnCollection('structure', 'structure')->count() > 1
		) {
			throw new \NotExpectedAction('Customers of more than one page or AMAP');
		}

		return \structure\StructureLib::getById($cCustomer->first()['structure']['id']);

	}

	/**
	 * « Envoyer l'invitation » à chaque adhérent sélectionné, à l'adresse de sa fiche, sous les règles
	 * de l'invitation d'un seul (`structure\Invite`). Toutes les invitations se pèsent avant que la
	 * première ne parte : une adresse refusée arrête le lot. La liste n'ayant pas de champ où rattacher
	 * l'erreur, le bandeau montre la raison de l'invitation, puis nomme l'adhérent
	 * (`Customer::inviteCollection`).
	 */
	public static function inviteCollection(\Collection $cCustomer): void {

		$cInvite = new \Collection();

		foreach($cCustomer as $eCustomer) {

			$eInvite = new \structure\Invite([
				'structure' => $eCustomer['structure'],
				'type' => \structure\Invite::CUSTOMER,
				'eCustomer' => $eCustomer,
				'eInvitePending' => \selling\CustomerInviteLib::getByCustomer($eCustomer)
			]);

			$eInvite->validate('canCreate', 'acceptCreate');

			$fw = new \FailWatch();

			$eInvite->build(['email'], ['email' => $eCustomer['email']]);

			$fw->validate(onKo: fn() => \Fail::log('amap\Customer::inviteCollection', ['eCustomer' => $eCustomer]));

			$cInvite[] = $eInvite;

		}

		foreach($cInvite as $eInvite) {
			\structure\InviteLib::create($eInvite);
		}

	}

	/**
	 * Le courriel à l'adhérent retiré, au nom de l'AMAP et à son adresse de réponse : ce que devient
	 * son adhésion, chacune de ses souscriptions et sa permanence. Rend le nombre de courriels remis,
	 * comme `SubscriptionRequestLib::notifyCreated()`.
	 */
	private static function notifyRetired(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): int {
		return self::notify($eStructureAmap, $eCustomer, fn() => MailUi::getCustomerRetiredMail($eStructureAmap, $eCustomer));
	}

	/** Le courriel à l'adhérent réintégré, de la même façon : ses souscriptions qui continuent et celles qui restent arrêtées. */
	private static function notifyRestored(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer): int {
		return self::notify($eStructureAmap, $eCustomer, fn() => MailUi::getCustomerRestoredMail($eStructureAmap, $eCustomer));
	}

	private static function notify(\structure\Structure $eStructureAmap, \selling\Customer $eCustomer, \Closure $content): int {

		if($eCustomer['email'] === NULL) {
			return 0;
		}

		new \mail\SendLib()
			->setStructure($eStructureAmap)
			->setCustomer($eCustomer)
			->setFromName($eStructureAmap['name'])
			->setTo($eCustomer['email'])
			->setReplyTo($eStructureAmap['legalEmail'])
			->setContent(...$content())
			->send();

		return 1;

	}

}
?>
