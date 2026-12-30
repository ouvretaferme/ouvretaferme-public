<?php
namespace amap;

class MembershipRequestLib extends MembershipRequestCrud {

	/**
	 * Le nombre d'avis qu'un collectif reçoit au plus dans une journée.
	 *
	 * Une constante et non un réglage : c'est une borne du produit contre l'envoi massif, pas une
	 * préférence du bureau. Le chiffre est pris sur le parc, dont le plus gros collectif compte
	 * 129 foyers : aucune journée honnête n'approche 50 demandes.
	 */
	const EMAIL_LIMIT_PER_DAY = 50;

	/**
	 * Les envois du formulaire qu'un même poste fait au plus dans l'heure, tous collectifs confondus.
	 *
	 * Chaque envoi fait partir un e-mail à l'adresse saisie, au nom du collectif : sans plafond, une
	 * liste d'adresses de tiers suffirait à leur en faire partir autant qu'on veut. Le chiffre laisse
	 * une famille ou un stand de distribution inscrire plusieurs foyers depuis la même connexion
	 * (valeur estimée, à revoir sur la mesure de la production).
	 */
	const THROTTLE_SCOPE = 'amap-membership-ip';
	const THROTTLE_WINDOW = 3600;
	const THROTTLE_LIMIT_IP = 20;

	/** Les jours où l'accueil du compte montre une réponse de refus, que la page de l'AMAP garde. */
	const REFUSED_DAYS = 30;

	/**
	 * Le tarif et le moyen ne se construisent que si la cotisation est demandée : une file pleine ne les montre pas,
	 * ni le formulaire d'un ancien adhérent dont l'adhésion court encore.
	 *
	 * La demande d'un invité à partager un contrat (`invitation`) ne construit que ce que sa carte montre :
	 * l'adresse est celle de l'invitation, l'identité celle de son compte hormis ce qui y manque
	 * (`SubscriptionInvitationLib::getNewMembershipRequest()`), et il ne demande aucun contrat, entrant
	 * dans une souscription qui a déjà sa place.
	 */
	public static function getPropertiesCreate(?string $origin = NULL): \Closure {

		return function(MembershipRequest $e) use ($origin) {

			$e->expects(['membershipAsked']);

			if($origin === 'invitation') {
				$properties = [...$e['propertiesAsked'], 'fields'];
			} else {
				$properties = ['firstName', 'lastName', 'email', 'phone', 'fields', 'contracts'];
			}

			if($e['membershipAsked']) {
				$properties[] = 'priceName';
				$properties[] = 'method';
			}

			return $properties;

		};

	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['refusedReason'];
	}

	/**
	 * Ce que le panneau d'acceptation poste : le tarif, seulement quand c'est au bureau de le choisir,
	 * et jamais pour une demande dont l'acceptation reprend l'adhésion en cours (`isMembershipCovered()`).
	 */
	public static function getPropertiesAccept(MembershipRequest $e): array {

		$e->expects(['eConfiguration']);

		return $e->isPriceChosenOnAccept($e['eConfiguration']) ? ['priceName'] : [];

	}

	/**
	 * Le formulaire d'adhésion s'ouvre-t-il ? La question de la création d'une demande
	 * (`MembershipRequest::acceptCreate()`), que les écrans posent sans l'élément.
	 */
	public static function isOpen(\structure\Structure $eStructure, Configuration $eConfiguration): bool {

		return new MembershipRequest([
			'amap' => $eStructure,
			'eConfiguration' => $eConfiguration
		])->acceptCreate();

	}

	/**
	 * Le formulaire d'adhésion vu d'une structure qui livre l'AMAP : `NULL` quand elle n'a plus à y
	 * inviter personne (rattachement absent ou retiré, AMAP fermée), sinon s'il s'ouvre. Le producteur
	 * envoie alors l'adresse à ses clients, qui demandent eux-mêmes leur adhésion au bureau.
	 */
	public static function isOpenForProducer(Producer $eProducer): ?bool {

		if(
			$eProducer->empty() or
			$eProducer['status'] !== Producer::ACTIVE or
			$eProducer['amap']->active() === FALSE
		) {
			return NULL;
		}

		return self::isOpen($eProducer['amap'], $eProducer['amap']->conf(Configuration::class));

	}

	/**
	 * Ce que le panneau d'acceptation, sa construction et la file des demandes en attente lisent pour
	 * savoir si l'acceptation écrira une adhésion : l'adhésion valide et non échue de la fiche, et les
	 * invitations qui attendent la décision. Sans verrou : `accept()` relit l'adhésion sous verrou
	 * avant d'écrire. `renewed` dit qu'un adhérent présent a déjà eu une adhésion : la suivante la renouvelle.
	 *
	 * Une demande déjà tranchée ne s'y lit pas : l'adhésion d'aujourd'hui ne dit rien de ce que son
	 * acceptation a écrit, que `fillMembershipReused()` retrouve.
	 */
	public static function fillMembershipCovered(\structure\Structure $eStructure, \Collection $cMembershipRequest): void {

		$eConfiguration = $eStructure->conf(Configuration::class);
		$cCustomer = new \Collection();

		foreach($cMembershipRequest as $eMembershipRequest) {

			self::applyMembershipOff($eConfiguration, $eMembershipRequest);

			if($eMembershipRequest['customer']->notEmpty()) {
				$cCustomer[$eMembershipRequest['customer']['id']] = $eMembershipRequest['customer'];
			}
		}

		$cCustomerInactive = $cCustomer->find(fn(\selling\Customer $eCustomer) => $eCustomer['status'] === \selling\Customer::INACTIVE);
		$cCustomerActive = $cCustomer->find(fn(\selling\Customer $eCustomer) => $eCustomer['status'] === \selling\Customer::ACTIVE);

		$cMembershipRetained = MembershipLib::getRetainedByCustomers($eStructure, $cCustomerActive);
		$cMembershipCurrent = MembershipLib::getCoveringByCustomers($eStructure, $cCustomerActive, \Clock::date());
		$cMembershipCurrent->mergeCollection(MembershipLib::getReturningByCustomers($eStructure, $cCustomerInactive), reindex: FALSE);

		foreach($cMembershipRequest as $eMembershipRequest) {

			$eCustomer = $eMembershipRequest['customer'];

			$eMembershipRequest['eMembershipCurrent'] = ($eCustomer->notEmpty() and $cMembershipCurrent->offsetExists($eCustomer['id'])) ?
				$cMembershipCurrent[$eCustomer['id']] :
				new Membership();

			$eMembershipRequest['renewed'] = ($eCustomer->notEmpty() and $cMembershipRetained->offsetExists($eCustomer['id']));

		}

		SubscriptionInvitationLib::fillByMembershipRequests($cMembershipRequest);

	}

	/**
	 * La période de l'adhésion que l'acceptation de chaque demande enregistrera, `membershipStartAt` et
	 * `membershipEndAt`, et la fin de celle qui court déjà, `membershipRunningEndAt`, NULL sans adhésion
	 * aujourd'hui. `accept()` la relit sous verrou avant d'écrire, par la même règle
	 * (`MembershipLib::getDefaultPeriod()`).
	 */
	public static function fillPeriod(Configuration $eConfiguration, \Collection $cMembershipRequest): void {

		$cCustomer = $cMembershipRequest
			->getColumnCollection('customer')
			->find(fn(\selling\Customer $eCustomer) => $eCustomer->notEmpty());

		$ccMembership = MembershipLib::getRunningByCustomers($cCustomer);

		foreach($cMembershipRequest as $eMembershipRequest) {

			$eCustomer = $eMembershipRequest['customer'];
			$cMembership = $eCustomer->empty() ? new \Collection() : ($ccMembership[$eCustomer['id']] ?? new \Collection());

			[$eMembershipRequest['membershipStartAt'], $eMembershipRequest['membershipEndAt']] = MembershipLib::calculatePeriod($eConfiguration, $cMembership, \Clock::date());

			// La période part du premier jour non couvert : la veille est le dernier jour des adhésions qui se suivent
			$eMembershipRequest['membershipRunningEndAt'] = ($eMembershipRequest['membershipStartAt'] > \Clock::date())
				? date('Y-m-d', strtotime($eMembershipRequest['membershipStartAt'].' - 1 day'))
				: NULL;

		}

	}

	/**
	 * Ce que l'espace adhérent dit à qui n'a pas d'adhésion valide : si le formulaire s'ouvre
	 * (`membershipRequestOpen`), la demande que le bureau n'a pas encore tranchée
	 * (`eMembershipRequestWaiting`, `getWaitingByUser()`), et le jour où sa dernière adhésion a pris fin
	 * (`membershipEndedAt`, NULL quand il n'en a jamais eu).
	 */
	public static function fillAsk(\structure\Structure $eStructure, Configuration $eConfiguration, \selling\Customer $eCustomer, \user\User $eUser): void {

		$cMembership = MembershipLib::getRetainedByCustomers($eStructure, new \Collection([$eCustomer['id'] => $eCustomer]));

		$eConfiguration['membershipRequestOpen'] = self::isOpen($eStructure, $eConfiguration);
		$eConfiguration['eMembershipRequestWaiting'] = self::getWaitingByUser($eStructure, $eConfiguration, $eUser);
		$eConfiguration['membershipEndedAt'] = ($cMembership->notEmpty() and $cMembership->first()->isEnded()) ? $cMembership->first()['endAt'] : NULL;

	}

	/**
	 * La fiche dont le formulaire peut dire l'adhésion au compte qui l'ouvre : la sienne, ou celle que
	 * l'AMAP connait sous son adresse vérifiée. Vide pour un visiteur, à qui le formulaire annonce une
	 * période qui part d'aujourd'hui : elle ne dit rien d'une adresse que l'AMAP connaitrait.
	 */
	public static function getCustomerByUser(\structure\Structure $eStructure, \user\User $eUser): \selling\Customer {

		if($eUser->empty()) {
			return new \selling\Customer();
		}

		return $eUser->isVerified() ?
			\selling\CustomerLib::getByEmailAndStructureKept($eUser['email'], $eStructure) :
			\selling\CustomerLib::getByUserAndStructure($eUser, $eStructure);

	}

	/**
	 * La configuration est reçue et non relue : l'appelant la tient déjà, la page publique l'ayant lue
	 * pour décider si le formulaire existe.
	 *
	 * Le formulaire et sa réception décident ici, une fois, si la cotisation est demandée, et la
	 * réception retient ce que le formulaire a montré.
	 *
	 * Le compte connecté qui envoie la demande, vide pour un visiteur : la réception le confronte à
	 * l'adresse postée (`MembershipRequest::isEmailProvedBy()`). Il ne se poste pas, aucune propriété
	 * du schéma ne le portant.
	 */
	public static function getNew(\structure\Structure $eStructure, Configuration $eConfiguration, \user\User $eUser = new \user\User()): MembershipRequest {

		$households = \selling\CustomerLib::getCountsByStructure($eStructure)[\selling\Customer::ACTIVE];

		$eConfiguration['cMethodAccepted'] = ConfigurationLib::getMembershipMethods($eConfiguration);

		$e = new MembershipRequest([
			'amap' => $eStructure,
			'eConfiguration' => $eConfiguration,
			'membershipAsked' => self::isMembershipAsked($eConfiguration, $households),
			'collectiveFull' => $eConfiguration->isCollectiveFull($households),
			'cContractFull' => ContractWaitingLib::getFullByAmap($eStructure),
			// Le formulaire relit ce qu'il a reçu pour le réafficher après un refus : sans ce défaut, il
			// lèverait sur une demande neuve, que rien n'a encore remplie.
			'fields' => [],
			'contracts' => NULL,
			'priceName' => NULL,
			'method' => new \payment\Method(),
			'status' => MembershipRequest::WAITING,
			'eUser' => $eUser,
			// La page qui suit l'envoi lit la confirmation, que seule une adresse prouvée pose dès la réception.
			'confirmedAt' => NULL,
			// La demande que le compte modifie : celle que la page a rouverte, que la réception confronte sous
			// verrou à celle qui attend encore.
			'eMembershipRequestWaiting' => new MembershipRequest()
		]);

		self::fillMembershipKept($e, self::getCustomerByUser($eStructure, $eUser));

		return $e;

	}

	/**
	 * L'adhésion que la personne retrouve en revenant (`eMembershipKept`), vide pour toute autre qu'un ancien
	 * adhérent dont l'adhésion court encore. Aucune cotisation ne lui est alors demandée : l'acceptation reprend
	 * cette adhésion (`MembershipRequest::isMembershipCovered()`), et si elle a fini avant la réponse, le bureau
	 * choisit le tarif en acceptant.
	 */
	public static function fillMembershipKept(MembershipRequest $e, \selling\Customer $eCustomer): void {

		$e['eMembershipKept'] = new Membership();

		if(
			$eCustomer->notEmpty() and
			$eCustomer['status'] === \selling\Customer::INACTIVE
		) {

			$cMembership = MembershipLib::getReturningByCustomers($e['amap'], new \Collection([$eCustomer['id'] => $eCustomer]));

			if($cMembership->notEmpty()) {
				$e['eMembershipKept'] = $cMembership->first();
				$e['membershipAsked'] = FALSE;
			}

		}

	}

	/**
	 * L'identité du compte connecté, que le formulaire public lui présente déjà remplie : le foyer
	 * qui a un compte n'a pas à ressaisir ce qu'il porte, et garde la main pour le corriger.
	 */
	public static function fillIdentity(MembershipRequest $e, \user\User $eUser): void {

		$properties = ['firstName', 'lastName', 'email', 'phone'];

		$eUser->expects($properties);

		foreach($properties as $property) {
			$e[$property] = $eUser[$property];
		}

	}

	/**
	 * Le formulaire rouvert sur la demande qui attend déjà le bureau (`getWaitingByUser()`), avec ce que
	 * le foyer y a répondu : l'envoi écrit sur cette demande, sans en déposer une seconde.
	 */
	public static function fillWaiting(MembershipRequest $e, MembershipRequest $eMembershipRequestWaiting): void {

		$e['eMembershipRequestWaiting'] = $eMembershipRequestWaiting;

		foreach(['firstName', 'lastName', 'email', 'phone', 'fields', 'contracts', 'priceName', 'method'] as $property) {
			$e[$property] = $eMembershipRequestWaiting[$property];
		}

	}

	/**
	 * La demande telle que le formulaire public la dépose.
	 *
	 * Quatre choses se décident ici et pas dans `build()`, qui ne juge que ce qui est posté : le sort
	 * d'une adresse déjà en attente, la cotisation annoncée au foyer, la reconnaissance du foyer déjà
	 * connu, et le lien qui confirme l'adresse. Le bureau n'est prévenu qu'à la confirmation
	 * (`confirm()`) : une demande que personne ne confirme ne lui arrive jamais.
	 *
	 * Le compte vérifié qui poste sa propre adresse l'a déjà confirmée : sa demande arrive au bureau
	 * sans lien (`createProved()`). Un compte non vérifié ne prouve rien, son adresse s'écrivant sans
	 * vérification, et passe par le lien comme un visiteur.
	 *
	 * Le formulaire rouvert sur une demande ne modifie qu'elle : envoyé sans le compte qui l'avait
	 * ouverte, il est refusé, le chemin du visiteur gardant la demande telle quelle sans le dire.
	 *
	 * ⚠️ Ce que la transaction garantit, c'est que la demande et le montant qu'on lui annonce
	 * sont écrits ensemble ou pas du tout. Elle ne borne pas le comptage, qu'aucun verrou ne tient :
	 * deux envois simultanés sur la dernière place lisent le même nombre et s'annoncent tous deux
	 * une cotisation. Dette connue, que le bureau rattrape en tranchant la file.
	 *
	 * ⚠️ Aucun `return` dans la transaction ouverte : le compteur resterait à 1 et le COMMIT ne
	 * partirait jamais.
	 */
	public static function create(MembershipRequest $e): void {

		$e->expects(['amap', 'firstName', 'lastName', 'email', 'phone', 'membershipAsked', 'eUser', 'eMembershipKept', 'eMembershipRequestWaiting', 'eConfiguration' => ['cMembershipPrice', 'emailForm']]);

		if(
			$e['eMembershipRequestWaiting']->notEmpty() and
			$e->isEmailProvedBy($e['eUser']) === FALSE
		) {
			MembershipRequest::fail('waiting.account');
			return;
		}

		// Une adresse que le compte connecté a prouvée ne reçoit que ce qu'il demande, et ne compte pas.
		if(
			$e->isEmailProvedBy($e['eUser']) === FALSE and
			self::isThrottled()
		) {
			MembershipRequest::fail('throttled');
			return;
		}

		// L'heure et l'adresse du formulaire, que le renvoi lit avant toute demande : quel que soit le sort
		// de l'adresse ci-dessous, il refuse de la même façon (`checkResend()`).
		\session\SessionLib::set(self::getSessionKeySentAt($e['amap']), \Clock::timestamp());
		\session\SessionLib::set(self::getSessionKeyEmail($e['amap']), $e['email']);

		if($e->isEmailProvedBy($e['eUser'])) {
			self::createProved($e);
			return;
		}

		// Une adresse déjà en attente sur ce collectif n'écrit pas de seconde demande, et la vue rend la
		// même page qu'à la première. Rien ne remonte au foyer par confort : le formulaire est anonyme,
		// et une réponse qui changerait dirait « cette adresse est connue ici » à qui en essaierait une
		// liste. La session prend la demande de l'adresse, pour que « Renvoyer l'e-mail » ne vise jamais
		// que l'adresse que la page affiche.
		MembershipRequest::model()->beginTransaction();

			// Sans demande en attente, le verrou de la file ne tient aucune ligne : celui de l'AMAP
			// range deux envois simultanés du formulaire l'un derrière l'autre, et le second relit la
			// demande du premier.
			DistributionLib::lockAmap($e['amap']);

			$eMembershipRequestWaiting = self::lockWaitingByEmail($e['amap'], $e['eConfiguration'], $e['email']);

			// Une demande confirmée est chez le bureau, et un lien encore valable se renvoie tel quel. Un
			// lien expiré laisse la place à une demande neuve, qui porte un lien neuf : la purge
			// effacerait de toute façon l'ancienne.
			$kept = (
				$eMembershipRequestWaiting->notEmpty() and
				($eMembershipRequestWaiting['confirmedAt'] !== NULL or $eMembershipRequestWaiting->acceptConfirm())
			);

			if($kept === FALSE) {

				if($eMembershipRequestWaiting->notEmpty()) {
					self::delete($eMembershipRequestWaiting);
				}

				self::prepareReceived($e);

				$e['token'] = $e->getNewToken();
				$e['sentAt'] = \Clock::datetime();
				$e['confirmedAt'] = NULL;

				parent::create($e);

			}

		MembershipRequest::model()->commit();

		// Le foyer dont le premier e-mail s'est perdu le reçoit de nouveau, sous les mêmes bornes que le
		// bouton de renvoi. Le compte est à part : seule une adresse en attente l'entame, et il avancerait
		// sinon le refus du bouton, qui la désignerait. Au plafond, rien ne part et rien ne le dit.
		if($kept) {

			\session\SessionLib::set(self::getSessionKey($e['amap']), $eMembershipRequestWaiting['id']);

			if(
				$eMembershipRequestWaiting->acceptResend() and
				$eMembershipRequestWaiting->isResendTooSoon() === FALSE and
				\user\ThrottleLib::acceptMailResend(self::getResendSubject($e['email'], 'form'))
			) {
				self::resend($eMembershipRequestWaiting);
			}

			return;

		}

		\session\SessionLib::set(self::getSessionKey($e['amap']), $e['id']);

		self::sendConfirm($e);

	}

	/**
	 * Le poste a-t-il dépassé son plafond d'envois du formulaire. L'envoi compte avant d'être jugé, et se
	 * juge sur la valeur que rend l'incrément : deux envois simultanés qui liraient le compteur avant de
	 * l'incrémenter passeraient tous les deux sur la même valeur.
	 */
	private static function isThrottled(): bool {
		return (\user\ThrottleLib::increment(self::THROTTLE_SCOPE, getIp(), self::THROTTLE_WINDOW) > self::THROTTLE_LIMIT_IP);
	}

	/**
	 * La demande d'un compte vérifié à sa propre adresse, qui naît confirmée comme après `confirm()`.
	 *
	 * Une demande confirmée qui attend déjà à cette adresse est celle que le bureau tranchera : elle
	 * reste seule, à sa place dans la file, et prend les réponses de cet envoi (`updateWaiting()`), sans
	 * second avis au bureau. La page qui suit l'envoi la lit pour dire la modification. Une
	 * demande non confirmée s'efface au profit de la neuve : le compte prouve la boite, et son lien ne
	 * servirait plus. C'est l'ordre de `SubscriptionInvitationLib::ask()` : la demande en attente relue
	 * sous verrou, l'écriture, puis l'avis une fois la transaction validée. L'AMAP se verrouille d'abord,
	 * comme dans `create()`, pour qu'un envoi de chaque sorte ne s'entrecroise pas.
	 *
	 * Le formulaire rouvert sur une demande que le bureau a tranchée depuis n'écrit rien : déposée en
	 * demande neuve, elle referait une adhésion à qui vient d'en obtenir une.
	 *
	 * La session prend la demande confirmée, créée ou gardée, pour que « Renvoyer l'e-mail » ne vise
	 * jamais une demande antérieure de la session sous une autre adresse.
	 *
	 * ⚠️ Aucun `return` dans la transaction ouverte : le compteur resterait à 1 et le COMMIT ne
	 * partirait jamais.
	 */
	private static function createProved(MembershipRequest $e): void {

		MembershipRequest::model()->beginTransaction();

			DistributionLib::lockAmap($e['amap']);

			$eMembershipRequestWaiting = self::lockWaitingByEmail($e['amap'], $e['eConfiguration'], $e['email']);

			$kept = ($eMembershipRequestWaiting->notEmpty() and $eMembershipRequestWaiting['confirmedAt'] !== NULL);

			$answered = (
				$e['eMembershipRequestWaiting']->notEmpty() and
				($kept === FALSE or $e['eMembershipRequestWaiting']->is($eMembershipRequestWaiting) === FALSE)
			);

			if($answered) {

				MembershipRequest::fail('waiting.answered');

			} else if($kept) {

				self::updateWaiting($eMembershipRequestWaiting, $e);

				$e['confirmedAt'] = $eMembershipRequestWaiting['confirmedAt'];
				$e['eMembershipRequestWaiting'] = $eMembershipRequestWaiting;

			} else {

				if($eMembershipRequestWaiting->notEmpty()) {
					self::delete($eMembershipRequestWaiting);
				}

				self::createConfirmed($e);

			}

		MembershipRequest::model()->commit();

		if($answered) {
			return;
		}

		\session\SessionLib::set(self::getSessionKey($e['amap']), $kept ? $eMembershipRequestWaiting['id'] : $e['id']);

		if($kept === FALSE) {
			self::notifyReceived($e);
		}

	}

	/**
	 * La demande dont l'adresse est déjà prouvée, qui naît donc confirmée, sans lien ni e-mail de
	 * confirmation, et arrive au bureau comme après `confirm()`. Deux appelants, deux preuves : le jeton
	 * de l'invitation à partager un contrat, reçu à cette adresse et à usage unique
	 * (`SubscriptionInvitationLib::ask()`), et le compte vérifié qui poste sa propre adresse
	 * (`createProved()`). Un compte non vérifié ne prouve rien, une adresse s'y écrivant sans
	 * vérification : sans l'une de ces preuves, la demande passe par le lien de `create()`.
	 *
	 * Écrite dans la transaction de l'appelant : l'avis au bureau se rend par `notifyReceived()`, une
	 * fois la transaction validée.
	 */
	public static function createConfirmed(MembershipRequest $e): void {

		$e->expects(['amap', 'firstName', 'lastName', 'email', 'phone', 'membershipAsked', 'eConfiguration' => ['cMembershipPrice']]);

		MembershipRequest::model()->beginTransaction();

			self::prepareReceived($e);

			$e['token'] = NULL;
			$e['sentAt'] = NULL;
			$e['confirmedAt'] = \Clock::datetime();

			parent::create($e);

		MembershipRequest::model()->commit();

	}

	/**
	 * Les réponses que le foyer renvoie, écrites sur sa demande en attente. L'adresse, la date et la fiche
	 * reconnue à la réception n'en font pas partie : c'est la même demande.
	 *
	 * Ce que le formulaire n'a pas demandé cette fois garde sa réponse, que le foyer n'a pas retirée : la
	 * cotisation d'une AMAP devenue complète, le moyen de règlement d'une AMAP qui n'en propose plus, un
	 * champ que le bureau a fermé, la liste d'attente d'un contrat où une place s'est libérée. La cotisation
	 * d'une adhésion qui court encore s'efface, elle : le formulaire dit qu'il n'y en a aucune à régler.
	 */
	private static function updateWaiting(MembershipRequest $eMembershipRequestWaiting, MembershipRequest $e): void {

		$e['fields'] += array_diff_key($eMembershipRequestWaiting['fields'], array_flip($e['eConfiguration']->getFormFieldsAsked()));

		$contracts = [
			...($e['contracts'] ?? []),
			...array_diff($eMembershipRequestWaiting['contracts'] ?? [], $e['cContractFull']->getIds())
		];

		$e['contracts'] = ($contracts === []) ? NULL : $contracts;

		$properties = ['firstName', 'lastName', 'phone', 'fields', 'contracts'];

		if($e['membershipAsked']) {
			self::applyAmountAnnounced($e);
			$properties = [...$properties, 'amount', 'priceName'];

			if($e['eConfiguration']->asksMembershipMethod()) {
				$properties[] = 'method';
			}

		} else if($e['eMembershipKept']->notEmpty()) {

			$e['amount'] = NULL;
			$e['priceName'] = NULL;
			$e['method'] = new \payment\Method();

			$properties = [...$properties, 'amount', 'priceName', 'method'];

		}

		foreach($properties as $property) {
			$eMembershipRequestWaiting[$property] = $e[$property];
		}

		self::update($eMembershipRequestWaiting, $properties);

	}

	/** Le bureau apprend qu'une demande confirmée l'attend, dans la limite du jour. */
	public static function notifyReceived(MembershipRequest $e): void {

		$e->expects(['amap', 'eConfiguration' => ['emailForm']]);

		if($e['eConfiguration']['emailForm'] and self::isEmailLimitReached($e['amap']) === FALSE) {
			self::sendReceived($e);
		}

	}

	/**
	 * Ce que la réception fige, quel que soit le chemin de la demande : la cotisation annoncée, et le
	 * foyer que le collectif connaît déjà sous cette adresse, rattaché dès la réception pour que
	 * l'acceptation prolonge son adhésion au lieu d'en faire un second adhérent.
	 */
	private static function prepareReceived(MembershipRequest $e): void {

		if($e['membershipAsked']) {
			self::applyAmountAnnounced($e);
		} else {
			$e['amount'] = NULL;
			$e['priceName'] = NULL;
			$e['method'] = new \payment\Method();
		}

		$e['customer'] = \selling\CustomerLib::getByEmailAndStructureKept($e['email'], $e['amap']);

	}

	/** Le montant du tarif choisi, que la demande fige avec son nom. */
	private static function applyAmountAnnounced(MembershipRequest $e): void {

		$e['amount'] = $e['eConfiguration']['cMembershipPrice']->find(fn(MembershipPrice $eMembershipPrice) => $eMembershipPrice['name'] === $e['priceName'])->first()['amount'];

		// Le formulaire poste le moyen coché même quand un tarif gratuit le masque.
		if($e['amount'] === 0.0) {
			$e['method'] = new \payment\Method();
		}

	}

	/**
	 * La session qui a envoyé la demande, seule à pouvoir en redemander le lien : la page ne porte ni
	 * le jeton ni l'identifiant, et un renvoi qui les lirait dans la requête enverrait des e-mails à
	 * qui on voudrait. La clé porte l'AMAP, une personne pouvant écrire à deux collectifs.
	 */
	public static function getSessionKey(\structure\Structure $eStructure): string {
		return 'amapMembershipRequest'.$eStructure['id'];
	}

	public static function getSessionKeySentAt(\structure\Structure $eStructure): string {
		return 'amapMembershipRequestSentAt'.$eStructure['id'];
	}

	public static function getSessionKeyEmail(\structure\Structure $eStructure): string {
		return 'amapMembershipRequestEmail'.$eStructure['id'];
	}

	/**
	 * Ce que les renvois à une adresse ont en commun, d'une session et d'un collectif à l'autre. Le bouton
	 * (`button`) et le formulaire reposté (`form`) se comptent à part.
	 */
	public static function getResendSubject(string $email, string $gesture): string {
		return 'amap-membership-'.$gesture.'-'.hash('sha256', mb_strtolower($email));
	}

	/**
	 * Le renvoi se juge sur ce que la session a envoyé, avant toute lecture de la demande : une réponse
	 * qui en dépendrait dirait si l'adresse est connue du collectif, ou déjà confirmée.
	 *
	 * La minute court depuis le formulaire, puis depuis chaque renvoi accepté, même quand rien ne part :
	 * `sentAt` reste, sur une demande confirmée, à l'heure du dernier envoi réel. Le plafond de l'heure
	 * se compte par adresse, le visiteur qui saisit celle d'un tiers pouvant changer de session.
	 */
	public static function checkResend(\structure\Structure $eStructure): void {

		$keySentAt = self::getSessionKeySentAt($eStructure);
		$keyEmail = self::getSessionKeyEmail($eStructure);

		if(
			\session\SessionLib::exists($keySentAt) === FALSE or
			\session\SessionLib::exists($keyEmail) === FALSE
		) {
			return;
		}

		if((int)\session\SessionLib::get($keySentAt) + MembershipRequest::RESEND_DELAY > \Clock::timestamp()) {
			MembershipRequest::fail('resendTooSoon');
			return;
		}

		if(\user\ThrottleLib::acceptMailResend(self::getResendSubject(\session\SessionLib::get($keyEmail), 'button')) === FALSE) {
			MembershipRequest::fail('resendThrottled');
			return;
		}

		\session\SessionLib::set($keySentAt, \Clock::timestamp());

	}

	/** La demande que cette session a envoyée à ce collectif, vide si elle n'en a envoyé aucune. */
	public static function getBySession(\structure\Structure $eStructure, Configuration $eConfiguration): MembershipRequest {

		$key = self::getSessionKey($eStructure);

		if(\session\SessionLib::exists($key) === FALSE) {
			return new MembershipRequest();
		}

		$e = MembershipRequest::model()
			->select(MembershipRequest::getSelection())
			->whereId((int)\session\SessionLib::get($key))
			->whereAmap($eStructure)
			->get();

		if($e->notEmpty()) {
			$e['eConfiguration'] = $eConfiguration;
		}

		return $e;

	}

	/** La demande que le lien désigne, bornée au collectif de l'adresse : un jeton ne se suit que chez lui. */
	public static function getByToken(\structure\Structure $eStructure, Configuration $eConfiguration, string $token): MembershipRequest {

		$e = MembershipRequest::model()
			->select(MembershipRequest::getSelection())
			->whereToken($token)
			->whereAmap($eStructure)
			->get();

		if($e->notEmpty()) {
			$e['eConfiguration'] = $eConfiguration;
		}

		return $e;

	}

	/**
	 * Le lien se renvoie tel quel : le premier e-mail reste bon, et seul `sentAt` avance. Rien ne part
	 * dans la minute d'un envoi fait depuis une autre session, et rien ne le dit : un refus désignerait
	 * l'adresse. Le refus de la minute se juge sur la session (`checkResend()`).
	 */
	public static function resend(MembershipRequest $e): void {

		if($e->isResendTooSoon()) {
			return;
		}

		$e['sentAt'] = \Clock::datetime();

		self::update($e, ['sentAt']);

		self::sendConfirm($e);

	}

	/**
	 * L'adresse est confirmée, et la demande arrive au bureau. Un lien suivi deux fois ne confirme
	 * qu'une fois : l'écriture ne touche que la ligne encore sans confirmation, et l'avis ne part
	 * qu'avec elle.
	 */
	public static function confirm(MembershipRequest $e): void {

		$e->expects(['amap', 'confirmedAt', 'eConfiguration' => ['emailForm']]);

		if($e['confirmedAt'] !== NULL) {
			return;
		}

		$e['confirmedAt'] = \Clock::datetime();

		// Écriture conditionnelle, donc un tableau de valeurs : la condition sur `confirmedAt` garde de
		// deux clics simultanés, que l'élément ne peut pas porter.
		$affected = MembershipRequest::model()
			->whereId($e['id'])
			->whereConfirmedAt(NULL)
			->update(['confirmedAt' => $e['confirmedAt']]);

		if($affected > 0) {
			self::notifyReceived($e);
		}

	}

	/**
	 * Les demandes jamais confirmées dont le lien a expiré s'effacent : personne ne les verra, et elles
	 * portent une adresse que rien n'atteste. Le délai est celui de chaque collectif, compté depuis la
	 * demande comme le lien lui-même (`MembershipRequest::acceptConfirm()`).
	 */
	public static function purgeUnconfirmed(): void {

		$cMembershipRequest = MembershipRequest::model()
			->select(['id', 'amap', 'status', 'createdAt'])
			->whereConfirmedAt(NULL)
			->whereStatus(MembershipRequest::WAITING)
			->getCollection();

		if($cMembershipRequest->empty()) {
			return;
		}

		$cConfiguration = Configuration::model()
			->select(['amap', 'formConfirmDays'])
			->whereAmap('IN', $cMembershipRequest->getColumnCollection('amap')->getIds())
			->getCollection(index: 'amap');

		foreach($cMembershipRequest as $eMembershipRequest) {

			// Une demande en erreur se journalise et laisse effacer les autres : elle revient au passage suivant.
			\structure\StructureLib::runIsolated(
				'amap/cron/membership:expire: structure '.$eMembershipRequest['amap']['id'].', membership request '.$eMembershipRequest['id'],
				function() use($eMembershipRequest, $cConfiguration) {

					$eMembershipRequest['eConfiguration'] = $cConfiguration[$eMembershipRequest['amap']['id']];

					if($eMembershipRequest->acceptConfirm() === FALSE) {
						self::delete($eMembershipRequest);
					}

				}
			);

		}

	}

	/**
	 * Les demandes faites à l'adresse de ce compte, que son accueil montre : celles qui attendent le
	 * bureau, puis celles qu'il a acceptées tant que le compte n'est pas rattaché à la fiche du foyer.
	 * Un foyer sorti de l'AMAP avant d'y être entré n'a plus rien où entrer, et la retrouve s'il est
	 * réintégré. Une demande refusée se montre avec sa réponse (`getRefusedShown()`). Une demande non
	 * confirmée n'en fait pas partie, faute de preuve que l'adresse est celle du compte.
	 *
	 * Indexée par AMAP, la plus récente d'un collectif remplace les précédentes.
	 */
	public static function getByUser(\user\User $eUser): \Collection {

		$eUser->expects(['email']);

		$cMembershipRequest = MembershipRequest::model()
			->select([
				'id', 'status', 'createdAt', 'refusedAt', 'refusedReason',
				'amap' => \structure\StructureElement::getSelection(),
				'customer' => ['user', 'status']
			])
			->whereEmail($eUser['email'])
			->whereConfirmedAt('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cMembershipRequestShown = new \Collection();
		$cMembershipRequestRefused = new \Collection();

		foreach($cMembershipRequest as $eMembershipRequest) {

			$amap = $eMembershipRequest['amap']['id'];

			if($eMembershipRequest['status'] === MembershipRequest::REFUSED) {
				$cMembershipRequestRefused[$amap] = $eMembershipRequest;
				continue;
			}

			$cMembershipRequestShown[$amap] = $eMembershipRequest;

			// La demande qui suit un refus prend sa place
			if($cMembershipRequestRefused->offsetExists($amap)) {
				$cMembershipRequestRefused->offsetUnset($amap);
			}

		}

		$cMembershipRequestShown = $cMembershipRequestShown->find(fn(MembershipRequest $e) => (
			$e['status'] === MembershipRequest::WAITING or
			(
				$e['customer']['user']->empty() and
				$e['customer']['status'] === \selling\Customer::ACTIVE
			)
		));

		foreach(self::getRefusedShown($eUser, $cMembershipRequestRefused) as $amap => $eMembershipRequest) {

			// Une demande déposée en double se refuse sans rien retirer à celle que le bureau a acceptée
			if($cMembershipRequestShown->offsetExists($amap) === FALSE) {
				$cMembershipRequestShown[$amap] = $eMembershipRequest;
			}

		}

		return $cMembershipRequestShown;

	}

	/** Un refus se montre `REFUSED_DAYS` jours, et plus du tout à qui a rejoint l'AMAP depuis. */
	private static function getRefusedShown(\user\User $eUser, \Collection $cMembershipRequest): \Collection {

		$shownFrom = date('Y-m-d H:i:s', \Clock::timestamp() - self::REFUSED_DAYS * 86400);

		$cMembershipRequestRecent = $cMembershipRequest->find(fn(MembershipRequest $e) => $e['refusedAt'] >= $shownFrom);

		if($cMembershipRequestRecent->empty()) {
			return $cMembershipRequestRecent;
		}

		$cCustomer = \selling\CustomerLib::getByUserAndStructures($eUser, $cMembershipRequestRecent->getColumnCollection('amap'));

		$cMembershipRequestShown = $cMembershipRequestRecent->find(fn(MembershipRequest $e) => (
			$cCustomer->offsetExists($e['amap']['id']) === FALSE or
			$cCustomer[$e['amap']['id']]['status'] !== \selling\Customer::ACTIVE
		));

		foreach($cMembershipRequestShown as $eMembershipRequest) {
			$eMembershipRequest['eConfiguration'] = $eMembershipRequest['amap']->conf(Configuration::class);
		}

		return $cMembershipRequestShown;

	}

	/**
	 * Le compte entre dans l'AMAP qui a accepté sa demande : la fiche du foyer lui est rattachée, par
	 * l'invitation quand elle attend encore, directement sinon. Rien ne se passe pour un compte dont
	 * l'adresse n'est pas celle d'une demande acceptée de ce collectif.
	 */
	public static function enter(\structure\Structure $eStructure, \user\User $eUser): void {

		$eUser->expects(['email']);

		// Lue avant qu'aucune structure ne soit ouverte, bornée par `whereEmail()` à
		// l'adresse du compte ; l'AMAP de la demande s'ouvre ensuite, sans migrer, pour l'entrée qui s'y écrit.
		$eMembershipRequest = MembershipRequest::model()
			->select([
				'id',
				'customer' => ['structure', 'user']
			])
			->whereAmap($eStructure)
			->whereEmail($eUser['email'])
			->whereStatus(MembershipRequest::ACCEPTED)
			->whereConfirmedAt('!=', NULL)
			->sort(['id' => SORT_DESC])
			->get();

		if(
			$eMembershipRequest->empty() or
			$eMembershipRequest['customer']->empty() or
			$eMembershipRequest['customer']['user']->notEmpty()
		) {
			return;
		}

		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

		$eCustomer = $eMembershipRequest['customer'];
		$eInvite = \selling\CustomerInviteLib::getByCustomer($eCustomer);

		if($eInvite->notEmpty()) {
			\structure\InviteLib::accept($eInvite, $eUser);
		} else {
			\selling\CustomerLib::associateUser($eCustomer, $eUser);
		}

	}

	/**
	 * La demande qui attend encore à cette adresse sur ce collectif, vide s'il n'y en a pas.
	 *
	 * Publique parce que c'est la règle elle-même, et qu'un test qui la lirait par ses effets ne
	 * saurait pas séparer « la demande n'a pas été écrite » de « la demande a été écrite ailleurs ».
	 *
	 * Sans index propre : `["amap", "status", "createdAt"]` borne déjà la lecture aux demandes en
	 * attente du collectif, une file que sa capacité tient à quelques dizaines de lignes.
	 */
	public static function getWaitingByEmail(\structure\Structure $eStructure, Configuration $eConfiguration, string $email): MembershipRequest {

		$e = self::whereWaitingByEmail($eStructure, $email)->get();

		if($e->notEmpty()) {
			$e['eConfiguration'] = $eConfiguration;
		}

		return $e;

	}

	/**
	 * La demande que ce compte peut modifier au formulaire : celle qui attend le bureau à l'adresse que le
	 * compte a prouvée (`MembershipRequest::isEmailProvedBy()`). Vide pour un visiteur et pour un compte
	 * non vérifié, à qui le formulaire montrerait les réponses d'un autre, et vide pour une demande non
	 * confirmée, que l'envoi remplace (`createProved()`).
	 */
	public static function getWaitingByUser(\structure\Structure $eStructure, Configuration $eConfiguration, \user\User $eUser): MembershipRequest {

		if($eUser->empty() or $eUser->isVerified() === FALSE) {
			return new MembershipRequest();
		}

		$e = self::getWaitingByEmail($eStructure, $eConfiguration, $eUser['email']);

		return ($e->notEmpty() and $e['confirmedAt'] !== NULL) ? $e : new MembershipRequest();

	}

	/**
	 * La même que `getWaitingByEmail()`, verrouillée : celle qu'une invitation s'apprête à lier (`SubscriptionInvitationLib::ask()`),
	 * que le bureau ne doit pas trancher entre la lecture et le lien. Le verrou porte sur ce que l'index
	 * parcourt, donc sur toute la file en attente du collectif : quelques dizaines de lignes, le temps
	 * d'une réponse.
	 */
	public static function lockWaitingByEmail(\structure\Structure $eStructure, Configuration $eConfiguration, string $email): MembershipRequest {

		$e = self::whereWaitingByEmail($eStructure, $email)->getForUpdate();

		if($e->notEmpty()) {
			$e['eConfiguration'] = $eConfiguration;
		}

		return $e;

	}

	/** Le refus reçu sous cette adresse, tant qu'aucune demande confirmée ne l'a suivi. */
	public static function getRefusedByEmail(\structure\Structure $eStructure, string $email): MembershipRequest {

		$e = MembershipRequest::model()
			->select(MembershipRequest::getSelection())
			->whereAmap($eStructure)
			->whereEmail($email)
			->whereConfirmedAt('!=', NULL)
			->sort(['id' => SORT_DESC])
			->get();

		return ($e->notEmpty() and $e['status'] === MembershipRequest::REFUSED) ? $e : new MembershipRequest();

	}

	private static function whereWaitingByEmail(\structure\Structure $eStructure, string $email): MembershipRequestModel {

		return MembershipRequest::model()
			->select(MembershipRequest::getSelection())
			->whereAmap($eStructure)
			->whereEmail($email)
			->whereStatus(MembershipRequest::WAITING)
			->sort(['id' => SORT_DESC]);

	}

	/**
	 * Le statut des demandes relu sous verrou et posé sur chacune, pour que la réponse soit jugée sur
	 * lui et non sur celui que la page a lu à son ouverture : le bureau ne tranche une demande qu'une
	 * fois, et une invitation ne s'y lie que tant qu'il ne l'a pas fait (`lockWaitingByEmail()`). Dans
	 * l'ordre des identifiants, pour que deux réponses en lot ne se croisent pas.
	 *
	 * Les réponses du foyer s'y relisent aussi, qu'il peut avoir modifiées depuis (`updateWaiting()`) :
	 * l'adhésion s'écrit sur celles que la demande garde. Le tarif d'une demande sans montant n'en est
	 * pas une, le bureau vient de le choisir (`getPropertiesAccept()`).
	 */
	private static function lockForAnswer(\Collection $cMembershipRequest): void {

		// Une copie : le tri ne touche pas l'ordre d'arrivée, celui où le lot s'écrit.
		$cMembershipRequestSorted = clone $cMembershipRequest;
		$cMembershipRequestSorted->sort(['id']);

		foreach($cMembershipRequestSorted as $eMembershipRequest) {

			$eMembershipRequestLocked = MembershipRequest::model()
				->select([
					'status',
					'firstName', 'lastName', 'phone', 'fields', 'contracts',
					'amount', 'priceName', 'method' => ['fqn', 'name']
				])
				->whereId($eMembershipRequest)
				->getForUpdate();

			if($eMembershipRequestLocked['amount'] === NULL) {
				$eMembershipRequestLocked->offsetUnset('priceName');
			}

			$eMembershipRequest->merge($eMembershipRequestLocked);

			self::applyMembershipOff($eMembershipRequest['amap']->conf(Configuration::class), $eMembershipRequest);

		}

	}

	/**
	 * Une demande en attente reçue avec un tarif, dans une AMAP qui a éteint la cotisation depuis : rien n'est plus à
	 * régler, et la demande se lit comme celle d'une AMAP sans cotisation. La ligne garde ce que le foyer a choisi
	 * tant que le bureau n'a pas répondu, pour une cotisation rallumée entre-temps.
	 */
	private static function applyMembershipOff(Configuration $eConfiguration, MembershipRequest $e): void {

		if(
			$e['status'] !== MembershipRequest::WAITING or
			$eConfiguration->hasFeature('membership')
		) {
			return;
		}

		$e['amount'] = NULL;
		$e['priceName'] = NULL;
		$e['method'] = new \payment\Method();

	}

	/**
	 * Le refus d'une réponse que la demande relue sous verrou n'admet plus, une fois la transaction
	 * close. Tranchée depuis l'ouverture de la page, elle rend l'alerte qui la nomme. Toujours en
	 * attente, elle est refusée par l'état qu'aucun autre membre du bureau ne change en répondant
	 * (adresse non confirmée, AMAP fermée, formulaire éteint), comme la route le faisait.
	 */
	private static function failAnswer(MembershipRequest $e, string $accept): void {

		if($e['status'] !== MembershipRequest::WAITING) {

			$fw = new \FailWatch();

			MembershipRequest::fail('status.answered', ['eMembershipRequest' => $e]);

			$fw->validate();

		}

		$e->validate($accept);

	}

	/**
	 * Le collectif a-t-il reçu aujourd'hui tous les avis qu'il recevra.
	 *
	 * Le formulaire est la première écriture anonyme du produit, et la porte du formulaire a sa propre
	 * borne, par poste (`THROTTLE_LIMIT_IP`) : celle-ci protège la boîte du bureau, que des envois
	 * venus de nombreux postes rempliraient quand même. Au delà de ce plafond du collectif, la demande
	 * s'écrit toujours et se lit dans le tableau, alors qu'un formulaire qui se fermerait pour tout le
	 * collectif refuserait un foyer de bonne foi sans laisser au bureau de quoi le rouvrir. Rien n'est
	 * donc visible du foyer, et aucun refus n'est levé.
	 */
	public static function isEmailLimitReached(\structure\Structure $eStructure): bool {

		return (self::countTodayByAmap($eStructure) > self::EMAIL_LIMIT_PER_DAY);

	}

	/**
	 * Les demandes que le collectif a reçues depuis minuit, celle qui vient d'être confirmée comprise.
	 * Comptées à la confirmation et non à l'envoi : c'est elle qui prévient le bureau.
	 */
	public static function countTodayByAmap(\structure\Structure $eStructure): int {

		$eStructure->expects(['id']);

		return MembershipRequest::model()
			->whereAmap($eStructure)
			->whereConfirmedAt('>=', \Clock::date())
			->count();

	}

	/**
	 * La cotisation est-elle demandée au foyer, que la réception retiendra.
	 *
	 * Non dans deux cas que l'écran du bureau sépare ensuite par la configuration : le collectif n'a
	 * aucun tarif, ou la file est pleine. Une place qu'on n'a pas ne se fait pas payer, et le foyer
	 * entre quand même dans la file : il n'est jamais refusé au formulaire.
	 */
	public static function isMembershipAsked(Configuration $eConfiguration, int $households): bool {

		$eConfiguration->expects(['cMembershipPrice', 'formCapacity']);

		return (
			$eConfiguration->hasMembershipPrice() and
			$eConfiguration->isCollectiveFull($households) === FALSE
		);

	}

	/**
	 * Le bureau fait entrer le foyer : le client, son adhésion, les trois références posées sur la
	 * demande, sa place sur la liste d'attente des contrats complets qu'il a demandés, et le partage
	 * du contrat auquel il a été invité.
	 *
	 * Une demande qui accompagne une invitation, pour une fiche dont l'adhésion court, reprend cette
	 * adhésion sans en écrire de seconde (`MembershipRequest::isMembershipCovered()`).
	 *
	 * Le tarif retenu est celui de la demande quand il est posé, le premier de la configuration sinon :
	 * un foyer à qui le formulaire a annoncé 25 € n'est pas facturé 30 € parce que le bureau a changé
	 * le réglage pendant que sa demande attendait. `$amountRead` est le montant que le panneau a annoncé
	 * au bureau, NULL quand il n'en annonçait aucun ou qu'il lui faisait choisir le tarif : le foyer qui
	 * en a choisi un autre depuis (`updateWaiting()`) fait refuser l'acceptation, et le bureau relit
	 * avant d'accepter. `$periodRead` est la période annoncée, de même (`MembershipRequest::getPeriodRead()`) : une adhésion
	 * que le bureau enregistre entre-temps la déplace, et la cotisation entière paierait d'autres jours
	 * que ceux qu'il a lus.
	 */
	public static function accept(MembershipRequest $e, ?float $amountRead, ?string $periodRead): void {

		$e->expects(['amap', 'firstName', 'lastName', 'email', 'phone', 'customer', 'contracts', 'amount', 'priceName', 'method', 'eConfiguration']);

		$fw = new \FailWatch();

		$e['hasAccount'] = \user\UserLib::getByEmail($e['email'], ['id'])->notEmpty();

		MembershipRequest::model()->beginTransaction();

			// Le verrou de l'AMAP, puis celui des contrats demandés, avant toute lecture : InnoDB fige
			// l'instantané à la première lecture, et ce qui se relit plus bas ne verrait ni le
			// renouvellement que le bureau valide pendant l'attente (la date de début de l'adhésion,
			// `prepareMembership()`), ni une inscription directe sur la liste d'attente
			// (`ContractWaitingLib::create()`). Les contrats dans l'ordre des identifiants, pour que deux
			// acceptations ne se croisent pas.
			DistributionLib::lockAmap($e['amap']);

			// Les contrats sont ceux que la demande garde, que le foyer peut avoir changés depuis l'ouverture
			// du panneau (`updateWaiting()`). La lecture est verrouillée : elle ne fige pas l'instantané.
			$contracts = array_map(intval(...), MembershipRequest::model()
				->select(['contracts'])
				->whereId($e)
				->getForUpdate()['contracts'] ?? []);
			sort($contracts);

			foreach($contracts as $contract) {
				Contract::model()->lockForUpdate(new Contract(['id' => $contract]));
			}

			// La demande en entier ensuite, puis les souscriptions qu'elle fait partager : l'ordre de `ask()`,
			// qui la verrouille avant la souscription.
			// Rien n'est encore écrit : la transaction se clôt sans rien défaire, comme dans `ask()`.
			self::lockForAnswer(new \Collection([$e]));

			if($e->acceptAccept() === FALSE) {
				MembershipRequest::model()->commit();
				self::failAnswer($e, 'acceptAccept');
			}

			// L'adhésion et l'état de la fiche relus sous verrou, que le bureau peut avoir changés depuis
			// l'ouverture du panneau. Les invitations se relisent sans verrou : `acceptByMembershipRequest()` rejuge
			// chacune sous celui de sa souscription, et aucune des deux issues n'écrit de seconde adhésion.
			$e['eMembershipCurrent'] = new Membership();

			if($e['customer']->notEmpty()) {

				\selling\Customer::model()->reloadForUpdate($e['customer'], ['status', 'user']);

				// Une fiche déjà rattachée à un compte d'une autre adresse n'a plus d'invitation à recevoir
				$e['hasAccount'] = ($e['hasAccount'] or $e['customer']['user']->notEmpty());

				$e['eMembershipCurrent'] = ($e['customer']['status'] === \selling\Customer::INACTIVE)
					? MembershipLib::getReturningByCustomers($e['amap'], new \Collection([$e['customer']]))->first() ?? new Membership()
					: MembershipLib::getCoveringForUpdate($e['amap'], $e['customer'], \Clock::date());

			}

			SubscriptionInvitationLib::fillByMembershipRequests(new \Collection([$e]));

			// Rien n'est encore écrit, comme pour la demande déjà tranchée.
			if(self::isAmountChanged($e, $amountRead)) {
				MembershipRequest::model()->commit();
				MembershipRequest::fail('amount.changed', ['eMembershipRequest' => $e]);
				$fw->validate();
			}

			self::fillPeriod($e['eConfiguration'], new \Collection([$e]));

			if(self::isPeriodChanged($e, $periodRead)) {
				MembershipRequest::model()->commit();
				MembershipRequest::fail('period.changed', ['eMembershipRequest' => $e]);
				$fw->validate();
			}

			// Couverte quand le panneau s'est construit, plus maintenant : le tarif que le bureau n'a pas
			// eu à choisir manque.
			if(
				$e->isPriceChosenOnAccept($e['eConfiguration']) and
				$e['priceName'] === NULL
			) {
				MembershipRequest::model()->commit();
				MembershipRequest::fail('priceName.check');
				$fw->validate();
			}

			// Lu avant le retour de l'ancien adhérent, dont l'état décide de reprendre son adhésion
			$covered = $e->isMembershipCovered();

			$phoneNew = $e->getCustomerPhoneNew();
			$customerKnown = $e['customer']->notEmpty();

			if($customerKnown === FALSE) {
				$eCustomer = self::createCustomer($e);
			} else {

				$eCustomer = $e['customer'];

				// L'ancien adhérent revient avec sa fiche (décidé le 2026-12-22), par le geste du bureau, qui
				// retire aussi les annulations que ses producteurs n'ont pas tranchées. Avant l'adhésion :
				// la vente de la cotisation n'admet qu'une fiche active.
				if($eCustomer['status'] === \selling\Customer::INACTIVE) {
					// L'acceptation de sa demande le prévient déjà.
					CustomerLib::restore($e['amap'], $eCustomer, notify: FALSE);
				}

			}

			// Le numéro que la personne vient de donner, sur la fiche que l'AMAP avait déjà
			if($phoneNew !== NULL) {
				$eCustomer['phone'] = $phoneNew;
				\selling\CustomerLib::update($eCustomer, ['phone']);
			}

			if($covered) {
				$eMembership = $e['eMembershipCurrent'];
			} else {
				$eMembership = self::prepareMembership($e, $eCustomer);
				MembershipLib::create($eMembership);
			}

			$e['status'] = MembershipRequest::ACCEPTED;
			$e['customer'] = $eCustomer;
			$e['membership'] = $eMembership;

			$properties = ['status', 'customer', 'membership'];

			// La demande acceptée ne garde pas une cotisation que personne n'a demandée (`applyMembershipOff()`)
			if($e['eConfiguration']->hasFeature('membership') === FALSE) {
				array_push($properties, 'amount', 'priceName', 'method');
			}

			MembershipRequest::model()
				->select($properties)
				->update($e);

			ContractWaitingLib::createByMembershipRequest($e, $eCustomer);

			SubscriptionInvitationLib::acceptByMembershipRequest($e, $eCustomer);

			// Une fiche neuve a reçu la sienne à sa création (`createCustomer()`)
			if(
				$customerKnown and
				$e['hasAccount'] === FALSE and
				$fw->ok()
			) {
				self::inviteCustomer($e, $eCustomer);
			}

		// ⚠️ Le cadriciel n'a pas de savepoint : `rollBack()` vide la pile entière, donc ce qu'il
		// défait est tout l'appel, fiche client et adhésion comprises.
		$fw->validate(
			onOk: fn() => MembershipRequest::model()->commit(),
			onKo: fn() => MembershipRequest::model()->rollBack()
		);

		self::sendAccepted($e, $eCustomer);

	}

	/**
	 * Le foyer de la demande, créé chez le collectif avec son invitation à ouvrir un compte.
	 *
	 * Un adhérent est un particulier, dont le pays est celui de l'AMAP : la demande ne pose ni l'un
	 * ni l'autre, et le client ne se construit pas sans eux. C'est le chemin de `page/customer.p.php`,
	 * à ceci près que les valeurs viennent de la demande et non d'un formulaire du bureau.
	 */
	private static function createCustomer(MembershipRequest $e): \selling\Customer {

		$e->expects(['hasAccount']);

		$eCustomer = new \selling\Customer([
			'structure' => $e['amap'],
			'user' => new \user\User()
		]);

		$eCustomer->build(['category', 'firstName', 'lastName', 'email', 'phone', 'deliveryCountry', 'invoiceCountry'], [
			'category' => \selling\Customer::PRIVATE,
			'firstName' => $e['firstName'],
			'lastName' => $e['lastName'],
			'email' => $e['email'],
			// Une demande reçue avant le contrôle de sa forme peut porter un numéro que la fiche refuse
			'phone' => MembershipRequest::parsePhone($e['phone']),
			'deliveryCountry' => $e['amap']['legalCountry']['id'],
			'invoiceCountry' => $e['amap']['legalCountry']['id']
		], new \PropertyList('create'));

		// Une adresse qui a déjà un compte entre par l'accueil de ce compte (`enter()`) : l'invitation
		// à en créer un lui ferait un second e-mail et une seconde porte vers la même fiche.
		\selling\CustomerLib::createForAmap($eCustomer, invite: ($e['hasAccount'] === FALSE));

		return $eCustomer;

	}

	/**
	 * L'invitation que l'e-mail d'acceptation annonce, pour une fiche que l'AMAP avait déjà et qu'aucun compte ne porte.
	 * Celle qui court encore à cette adresse est renvoyée : un e-mail de re-souscription peut en porter le lien
	 * (`SubscriptionLib::getInviteByCustomer()`), qu'une invitation neuve rendrait caduc.
	 */
	private static function inviteCustomer(MembershipRequest $e, \selling\Customer $eCustomer): void {

		$eCustomer['structure'] = $e['amap'];

		$eInvite = \selling\CustomerInviteLib::getByCustomer($eCustomer);

		if(
			$eInvite->notEmpty() and
			$eInvite['email'] !== NULL and
			$eInvite->acceptEmail($e['email']) and
			$eInvite->acceptExpired()
		) {
			\structure\InviteLib::resend($eInvite);
		} else {
			\structure\InviteLib::create(new \structure\Invite([
				'structure' => $e['amap'],
				'type' => \structure\Invite::CUSTOMER,
				'email' => $e['email'],
				'eCustomer' => $eCustomer
			]));
		}

	}

	/**
	 * L'adhésion que l'acceptation crée, valide et venue du formulaire.
	 *
	 * Valide dès l'acceptation, comme celle que le bureau saisit (`MembershipLib::getNew()`) : la
	 * souscription n'admet qu'une adhésion valide (`SubscriptionLib`, `cCustomerMembershipValid`), et
	 * rien ne fait passer une adhésion attendue à valide. Le règlement de la cotisation se suit sur
	 * sa vente, pas sur l'adhésion.
	 *
	 * Les deux dates viennent de `MembershipLib`, qui sait déjà prolonger : un foyer reconnu dont
	 * l'adhésion court encore repart au lendemain de son échéance, et c'est ce qui fait de CL-74 un
	 * renouvellement plutôt qu'un doublon.
	 */
	private static function prepareMembership(MembershipRequest $e, \selling\Customer $eCustomer): Membership {

		// Une demande reçue sans cotisation prend le tarif que le bureau a choisi en l'acceptant
		// (`getPropertiesAccept()`), dont `build()` a figé le nom. Le nom suffit à retrouver le montant :
		// deux tarifs d'une AMAP ne portent jamais le même (`MembershipPrice::name.duplicate`).
		if($e['amount'] === NULL and $e['priceName'] !== NULL) {
			$amount = $e['eConfiguration']['cMembershipPrice']->find(fn(MembershipPrice $eMembershipPrice) => $eMembershipPrice['name'] === $e['priceName'])->first()['amount'];
		} else {
			$amount = $e['amount'];
		}

		return new Membership([
			'amap' => $e['amap'],
			'customer' => $eCustomer,
			'eConfiguration' => $e['eConfiguration'],
			'amount' => $amount,
			'priceName' => $e['priceName'],
			'method' => $e['method'],
			'startAt' => $e['membershipStartAt'],
			'endAt' => $e['membershipEndAt'],
			'status' => Membership::VALID,
			'source' => Membership::FORM
		]);

	}

	/**
	 * Le refus, et avec lui celui du partage que la demande portait : l'invitation qui l'a fait naître
	 * se clôt dans la même transaction, pour que le titulaire ne lise jamais une invitation qui attend
	 * un bureau qui a déjà répondu.
	 *
	 * Le message reste nul quand le bureau n'en écrit pas, et le foyer reçoit alors le refus sans
	 * explication : c'est ce que l'écran annonce sous le champ.
	 */
	public static function refuse(MembershipRequest $e): void {

		$e->expects(['amap', 'firstName', 'email', 'refusedReason']);

		MembershipRequest::model()->beginTransaction();

			// Rien n'est encore écrit : la transaction se clôt sans rien défaire, comme dans `ask()`.
			self::lockForAnswer(new \Collection([$e]));

			if($e->acceptRefuse() === FALSE) {
				MembershipRequest::model()->commit();
				self::failAnswer($e, 'acceptRefuse');
			}

			$e['status'] = MembershipRequest::REFUSED;
			$e['refusedAt'] = new \Sql('NOW()');

			MembershipRequest::model()
				->select(['status', 'refusedAt', 'refusedReason'])
				->update($e);

			SubscriptionInvitationLib::declineByMembershipRequest($e);

		MembershipRequest::model()->commit();

		self::sendRefused($e);

	}

	/**
	 * Les demandes d'un lot se tranchent dans une seule AMAP : le panneau pèse sa capacité, ses tarifs
	 * et ses demandes en attente, qu'une sélection de deux AMAP mêlerait. Sans plafond (Q3) : le lot
	 * ne prend que les demandes en attente de l'AMAP, chacune une fois.
	 */
	public static function validateCollection(\Collection $cMembershipRequest): \structure\Structure {

		if($cMembershipRequest->getColumnCollection('amap', 'amap')->count() > 1) {
			throw new \NotExpectedAction('Membership requests of more than one AMAP');
		}

		return $cMembershipRequest->first()['amap'];

	}

	/**
	 * Les contrats encore complets que chaque demande a demandés, comme
	 * `ContractWaitingLib::getFullByMembershipRequest()` pour une seule, sur une lecture des contrats
	 * de l'AMAP faite une fois pour le lot.
	 */
	public static function fillContractFull(\structure\Structure $eStructure, \Collection $cMembershipRequest): void {

		$cContractFull = ContractWaitingLib::getFullByAmap($eStructure);

		foreach($cMembershipRequest as $eMembershipRequest) {

			$contracts = $eMembershipRequest['contracts'] ?? [];

			$eMembershipRequest['cContractFull'] = $cContractFull->find(fn(Contract $eContract) => in_array($eContract['id'], $contracts, TRUE));

		}

	}

	/**
	 * Ce que le panneau et l'écriture d'un lot lisent sur chaque demande : la configuration de l'AMAP,
	 * lue une fois, l'adhésion qui court et les invitations (`fillMembershipCovered()`), et l'ordre
	 * d'arrivée de la file (`getByAmap()`), celui où le lot s'écrit.
	 */
	public static function prepareCollection(\Collection $cMembershipRequest, Configuration $eConfiguration): void {

		foreach($cMembershipRequest as $eMembershipRequest) {
			$eMembershipRequest['eConfiguration'] = $eConfiguration;
		}

		$cMembershipRequest->sort(['createdAt', 'id']);

		self::fillMembershipCovered($cMembershipRequest->first()['amap'], $cMembershipRequest);
		self::fillPeriod($eConfiguration, $cMembershipRequest);
		MembershipLib::fillDroppedByRequests($cMembershipRequest->first()['amap'], $eConfiguration, $cMembershipRequest);

	}

	/**
	 * Chaque demande du lot, dans l'ordre d'arrivée, par `accept()` : sa transaction, son verrou et ses
	 * courriels. Une demande tranchée par un autre membre du bureau depuis l'ouverture du panneau lève
	 * `status.answered`, qui la nomme, avant que le lot écrive, et une demande dont le montant n'est plus
	 * celui que le panneau annonçait lève `amount.changed`, ou `period.changed` pour sa période. Changée
	 * pendant la boucle, elle l'arrête de même, et les demandes déjà passées restent acceptées, comme les dates déjà annulées d'une
	 * annulation en lot (arbitrage du 23/11). Tout autre refus de la boucle se double d'`accept.stopped`,
	 * qui nomme la demande et compte celles qui sont passées : le bureau en a choisi plusieurs, et le
	 * refus d'un champ ne dit pas laquelle il concerne.
	 *
	 * @param array $amountsRead Le montant annoncé de chaque demande, par id ; une demande sans montant n'y est pas.
	 * @param array $periodsRead Sa période annoncée, par id ; une demande qui garde son adhésion n'y est pas.
	 * @return int Le nombre de demandes acceptées.
	 */
	public static function acceptCollection(\Collection $cMembershipRequest, array $amountsRead, array $periodsRead): int {

		$fw = new \FailWatch();

		// Une lecture verrouillée lit la dernière réponse validée, là où une lecture simple, dans la
		// transaction d'un appelant, lirait l'instantané qu'elle a figé. Rien n'est encore écrit : la
		// transaction se clôt sans rien défaire, comme dans `ask()`, et chaque `accept()` reprend son verrou.
		MembershipRequest::model()->beginTransaction();

			self::lockForAnswer($cMembershipRequest);

		MembershipRequest::model()->commit();

		foreach($cMembershipRequest as $eMembershipRequest) {

			if($eMembershipRequest->acceptAccept() === FALSE) {
				self::failAnswer($eMembershipRequest, 'acceptAccept');
			}

			if(self::isAmountChanged($eMembershipRequest, $amountsRead[$eMembershipRequest['id']] ?? NULL)) {
				MembershipRequest::fail('amount.changed', ['eMembershipRequest' => $eMembershipRequest]);
				$fw->validate();
			}

			if(self::isPeriodChanged($eMembershipRequest, $periodsRead[$eMembershipRequest['id']] ?? NULL)) {
				MembershipRequest::fail('period.changed', ['eMembershipRequest' => $eMembershipRequest]);
				$fw->validate();
			}

		}

		$accepted = 0;

		foreach($cMembershipRequest as $eMembershipRequest) {

			try {
				self::accept($eMembershipRequest, $amountsRead[$eMembershipRequest['id']] ?? NULL, $periodsRead[$eMembershipRequest['id']] ?? NULL);
			} catch(\FailAction $action) {

				$fw = $action->getFailWatch();

				if(
					$fw->has('MembershipRequest::status.answered') === FALSE and
					$fw->has('MembershipRequest::amount.changed') === FALSE and
					$fw->has('MembershipRequest::period.changed') === FALSE
				) {
					MembershipRequest::fail('accept.stopped', ['eMembershipRequest' => $eMembershipRequest, 'accepted' => $accepted]);
				}

				throw $action;

			}

			$accepted++;

		}

		return $accepted;

	}

	/**
	 * Si l'adhésion s'écrirait à un autre montant que celui que le bureau a lu (décidé le 2026-12-22).
	 * Une acceptation qui reprend l'adhésion en cours n'en écrit aucun.
	 */
	private static function isAmountChanged(MembershipRequest $e, ?float $amountRead): bool {

		return (
			$e->isMembershipCovered() === FALSE and
			$e['amount'] !== $amountRead
		);

	}

	/** La période que l'acceptation écrirait n'est plus celle que le bureau a lue, NULL quand il n'en a lu aucune. */
	private static function isPeriodChanged(MembershipRequest $e, ?string $periodRead): bool {

		return (
			$e->isMembershipCovered() === FALSE and
			$periodRead !== NULL and
			$e->getPeriodRead() !== $periodRead
		);

	}


	/**
	 * Comme `acceptCollection()`, par `refuse()` : chaque demande reçoit le même message du bureau.
	 *
	 * @return int Le nombre de demandes refusées.
	 */
	public static function refuseCollection(\Collection $cMembershipRequest): int {

		// Comme `acceptCollection()`.
		MembershipRequest::model()->beginTransaction();

			self::lockForAnswer($cMembershipRequest);

		MembershipRequest::model()->commit();

		foreach($cMembershipRequest as $eMembershipRequest) {

			if($eMembershipRequest->acceptRefuse() === FALSE) {
				self::failAnswer($eMembershipRequest, 'acceptRefuse');
			}

		}

		foreach($cMembershipRequest as $eMembershipRequest) {
			self::refuse($eMembershipRequest);
		}

		return $cMembershipRequest->count();

	}

	/** Combien de demandes confirmées `getByAmap()` rend dans cet état. */
	public static function countByAmap(\structure\Structure $eStructure, string $status): int {

		$eStructure->expects(['id']);

		return MembershipRequest::model()
			->whereAmap($eStructure)
			->whereStatus($status)
			->whereConfirmedAt('!=', NULL)
			->count();

	}

	/** La file, la plus ancienne en tête : `createdAt` porte l'ordre d'arrivée et lui seul. Le bureau ne voit que les adresses confirmées. */
	public static function getByAmap(\structure\Structure $eStructure, string $status): \Collection {

		$eStructure->expects(['id']);

		return MembershipRequest::model()
			->select(MembershipRequest::getSelection())
			->whereAmap($eStructure)
			->whereStatus($status)
			->whereConfirmedAt('!=', NULL)
			->sort(['createdAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Pose `membershipReused` sur chaque demande : vrai quand l'acceptation a repris une adhésion qui
	 * courait au lieu d'en écrire une (`accept()`), et qu'aucune cotisation n'a donc été demandée.
	 *
	 * Seule l'acceptation écrit une adhésion `FORM` (`prepareMembership()`) : une adhésion saisie par
	 * le bureau n'est donc jamais celle d'une demande, et une adhésion `FORM` n'est celle que de la
	 * première demande acceptée qui la porte, les suivantes l'ayant reprise.
	 */
	public static function fillMembershipReused(\Collection $cMembershipRequest): void {

		$memberships = [];

		foreach($cMembershipRequest as $eMembershipRequest) {
			if($eMembershipRequest['membership']->notEmpty()) {
				$memberships[] = $eMembershipRequest['membership']['id'];
			}
		}

		$cMembershipRequestFirst = ($memberships === []) ? new \Collection() : MembershipRequest::model()
			->select([
				'membership',
				'first' => new \Sql('MIN(id)', 'int')
			])
			->whereMembership('IN', array_unique($memberships))
			->whereStatus(MembershipRequest::ACCEPTED)
			->group('membership')
			->getCollection(NULL, NULL, 'membership');

		foreach($cMembershipRequest as $eMembershipRequest) {

			$eMembership = $eMembershipRequest['membership'];

			$eMembershipRequest['membershipReused'] = (
				$eMembership->notEmpty() and (
					$eMembership['source'] === Membership::OFFICE or
					$cMembershipRequestFirst[$eMembership['id']]['first'] !== $eMembershipRequest['id']
				)
			);

		}

	}

	/**
	 * Les contrats dont chaque demande a demandé la liste d'attente, posés en `cContract`, en une
	 * requête pour toute la file. Un contrat supprimé depuis disparaît de la liste sans rien dire.
	 */
	public static function fillContracts(\Collection $cMembershipRequest): void {

		$contracts = array_merge([], ...array_filter($cMembershipRequest->getColumn('contracts'), is_array(...)));

		$cContract = ($contracts === []) ? new \Collection() : Contract::model()
			->select(['id', 'name'])
			->whereId('IN', array_unique($contracts))
			->getCollection(NULL, NULL, 'id');

		foreach($cMembershipRequest as $eMembershipRequest) {
			$eMembershipRequest['cContract'] = ($eMembershipRequest['contracts'] === NULL) ? new \Collection() : $cContract->find(fn(Contract $eContract) => in_array($eContract['id'], $eMembershipRequest['contracts'], TRUE));
		}

	}

	/**
	 * Les autres demandes du même foyer probable, posées sur chaque demande : `cMembershipRequestHousehold`
	 * pour même nom et même adresse, `cMembershipRequestSameName` et `cMembershipRequestSameAddress`
	 * quand une seule des deux se retrouve. La cotisation se paie par foyer quand l'AMAP le règle ainsi,
	 * et le bureau qui accepte la seconde doit savoir que la première existe.
	 *
	 * Les demandes comparées sont celles que le bureau voit, en attente ou acceptées : une demande
	 * refusée ne fait entrer personne. Le nom se compare sans la casse, l'adresse aussi sans la
	 * ponctuation, que chacun écrit à sa façon ; une adresse vide ne rapproche rien.
	 *
	 * Une personne revenue a plusieurs demandes sous une même fiche : elle n'est nommée qu'une fois, par
	 * celle qui ressemble le plus, la dernière à ressemblance égale.
	 */
	public static function fillHouseholds(\structure\Structure $eStructure, \Collection $cMembershipRequest): void {

		$cMembershipRequestCompared = MembershipRequest::model()
			->select(['id', 'firstName', 'lastName', 'fields', 'status', 'customer' => ['status']])
			->whereAmap($eStructure)
			->whereStatus('IN', [MembershipRequest::WAITING, MembershipRequest::ACCEPTED])
			->whereConfirmedAt('!=', NULL)
			->sort(['createdAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		$keys = [];

		foreach($cMembershipRequestCompared as $eMembershipRequestCompared) {
			$keys[$eMembershipRequestCompared['id']] = self::getHouseholdKeys($eMembershipRequestCompared);
		}

		foreach($cMembershipRequest as $eMembershipRequest) {

			[$name, $address] = self::getHouseholdKeys($eMembershipRequest);

			// De la plus forte ressemblance à la plus faible
			$properties = ['cMembershipRequestHousehold', 'cMembershipRequestSameName', 'cMembershipRequestSameAddress'];

			foreach($properties as $property) {
				$eMembershipRequest[$property] = new \Collection();
			}

			$named = [];

			foreach($cMembershipRequestCompared as $id => $eMembershipRequestCompared) {

				// La fiche de la personne se dit pour elle-même (`MembershipRequestUi::getHousehold()`), elle ne se compare pas
				if(
					$id === $eMembershipRequest['id'] or
					($eMembershipRequest['customer']->notEmpty() and $eMembershipRequestCompared['customer']->is($eMembershipRequest['customer']))
				) {
					continue;
				}

				[$nameCompared, $addressCompared] = $keys[$id];

				$sameName = ($name === $nameCompared);
				$sameAddress = ($address !== NULL and $address === $addressCompared);

				if($sameName and $sameAddress) {
					$rank = 0;
				} else if($sameName) {
					$rank = 1;
				} else if($sameAddress) {
					$rank = 2;
				} else {
					continue;
				}

				$eCustomer = $eMembershipRequestCompared['customer'];

				if($eCustomer->notEmpty()) {

					if(isset($named[$eCustomer['id']])) {

						[$rankNamed, $idNamed] = $named[$eCustomer['id']];

						if($rankNamed < $rank) {
							continue;
						}

						$eMembershipRequest[$properties[$rankNamed]]->offsetUnset($idNamed);

					}

					$named[$eCustomer['id']] = [$rank, $id];

				}

				$eMembershipRequest[$properties[$rank]][$id] = $eMembershipRequestCompared;

			}

		}

	}

	/** @return array{0: string, 1: ?string} */
	private static function getHouseholdKeys(MembershipRequest $e): array {

		$address = $e->getField(MembershipRequest::FIELD_ADDRESS);

		if(is_string($address)) {
			$address = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($address)));
		}

		return [
			mb_strtolower($e['lastName']),
			($address === NULL or $address === '') ? NULL : $address
		];

	}

	/**
	 * La dernière demande acceptée de chaque adhérent, posée en `eMembershipRequest` : c'est elle qui
	 * porte ce que le foyer a répondu au formulaire, les réponses n'étant jamais recopiées sur sa fiche.
	 * Un adhérent inscrit par le bureau n'en a aucune et reçoit une demande vide.
	 *
	 * Indexée par client, une ligne remplace la précédente (`ModuleModel::addToCollection()`) : le tri
	 * croissant laisse donc à chacun sa dernière demande, comme `MembershipLib::fillForCustomers()`.
	 */
	public static function fillForCustomers(\structure\Structure $eStructure, \Collection $cCustomer): void {

		$cMembershipRequest = MembershipRequest::model()
			->select(['id', 'customer', 'fields'])
			->whereAmap($eStructure)
			->whereStatus(MembershipRequest::ACCEPTED)
			->whereCustomer('IN', $cCustomer)
			->sort(['createdAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(NULL, NULL, 'customer');

		foreach($cCustomer as $eCustomer) {
			$eCustomer['eMembershipRequest'] = $cMembershipRequest->offsetExists($eCustomer['id']) ? $cMembershipRequest[$eCustomer['id']] : new MembershipRequest();
		}

	}

	/** Les trois compteurs de l'en-tête, en une requête, sur les seules adresses confirmées. Un état sans ligne rend zéro et non rien. */
	public static function getCounts(\structure\Structure $eStructure): array {

		$counts = [
			MembershipRequest::WAITING => 0,
			MembershipRequest::ACCEPTED => 0,
			MembershipRequest::REFUSED => 0
		];

		$cMembershipRequest = MembershipRequest::model()
			->select(['status', 'total' => new \Sql('COUNT(*)', 'int')])
			->whereAmap($eStructure)
			->whereConfirmedAt('!=', NULL)
			->group('status')
			->getCollection(NULL, NULL, 'status');

		foreach($cMembershipRequest as $status => $eMembershipRequest) {
			$counts[$status] = $eMembershipRequest['total'];
		}

		return $counts;

	}

	/**
	 * La fusion de deux fiches clientes : les demandes suivent la fiche conservée.
	 *
	 * Écriture de masse, donc un tableau de valeurs : un élément porteur d'un id réduirait la portée
	 * de l'`UPDATE` à sa seule ligne (`Module::getUpdateCondition()`). Aucune suppression, aucune clé
	 * unique ne s'y heurte, les demandes des deux fiches formant un seul historique.
	 */
	public static function updateCustomer(\selling\Customer $eCustomerFrom, \selling\Customer $eCustomerTo): void {

		MembershipRequest::model()
			->whereCustomer($eCustomerFrom)
			->whereAmap($eCustomerFrom['structure'])
			->update(['customer' => $eCustomerTo]);

	}

	/** À la personne qui a fait la demande, le lien qui confirme son adresse. */
	private static function sendConfirm(MembershipRequest $e): void {

		new \mail\SendLib()
			->setStructure($e['amap'])
			->setFromName($e['amap']['name'])
			->setTo($e['email'])
			->setReplyTo($e['amap']['legalEmail'])
			->setContent(...MembershipRequestUi::getConfirmMail($e))
			->send();

	}

	/** R-73, au bureau : l'adresse légale du collectif, un envoi par demande confirmée. */
	private static function sendReceived(MembershipRequest $e): void {

		$eStructure = $e['amap'];

		new \mail\SendLib()
			->setStructure($eStructure)
			->setFromName($eStructure['name'])
			->setTo($eStructure['legalEmail'])
			->setContent(...MembershipRequestUi::getReceivedMail($e))
			->send();

	}

	private static function sendAccepted(MembershipRequest $e, \selling\Customer $eCustomer): void {

		new \mail\SendLib()
			->setStructure($e['amap'])
			->setCustomer($eCustomer)
			->setFromName($e['amap']['name'])
			->setTo($e['email'])
			->setReplyTo($e['amap']['legalEmail'])
			->setContent(...MembershipRequestUi::getAcceptedMail($e))
			->send();

	}

	private static function sendRefused(MembershipRequest $e): void {

		new \mail\SendLib()
			->setStructure($e['amap'])
			->setFromName($e['amap']['name'])
			->setTo($e['email'])
			->setReplyTo($e['amap']['legalEmail'])
			->setContent(...MembershipRequestUi::getRefusedMail($e))
			->send();

	}

}
?>
