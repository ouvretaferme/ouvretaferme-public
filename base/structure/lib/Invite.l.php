<?php
namespace structure;

class InviteLib extends InviteCrud {

	public static function getPropertiesCreate(?string $origin = NULL): \Closure {

		// Le sous-groupe n'est pas exposé à l'API : c'est une notion du produit INRAE, derrière un
		// drapeau, et l'endpoint des invitations garde une surface étroite — il n'y donne pas
		// davantage les droits d'administrateur. L'écarter ici plutôt que de rendre facultatif le
		// contrôle qui le borne : memberSection.check a besoin de la liste des sous-groupes
		// ouverts, que seul l'écran prépare.
		$properties = ($origin === 'api')
			? ['memberRole', 'email', 'limit', 'expiresAt']
			// `member` avant `email`, dont l'étape `required` le lit. Une personne sans compte se désigne
			// depuis sa ligne d'équipe seule, comme le sous-groupe : l'API ne la propose pas.
			: ['memberRole', 'memberSection', 'member', 'email', 'limit', 'expiresAt'];

		return function(Invite $eInvite) use ($properties) {

			return match($eInvite['type']) {
				Invite::MEMBER => $properties,
				Invite::CUSTOMER => ['email', 'limit'],
				Invite::PRODUCER => ['email', 'limit', 'expiresAt']
			};

		};

	}

	/**
	 * Le lien d'invitation d'un groupe : une invitation sans adresse ni limite, qui vaut pour qui l'ouvre et autant de fois
	 * qu'on veut. Un lien vaut pour un rôle et un sous-groupe : sans les nommer, c'est celui du groupe entier, au rôle de
	 * son public ordinaire.
	 *
	 * Le rôle entre dans la recherche : la page publique d'une collecte mène au lien du groupe, et celui
	 * d'un autre rôle, qui a la même forme, y ferait entrer n'importe quelle ferme à ce rôle.
	 */
	public static function getLinkByStructure(Structure $eStructure, Role $eRole = new Role(), Section $eSection = new Section()): Invite {

		if($eRole->empty()) {
			$eRole = self::getLinkRole($eStructure);
		}

		if($eRole->empty()) {
			return new Invite();
		}

		return Invite::model()
			->select(['id', 'key', 'email', 'memberRole', 'memberSection', 'used', 'limit', 'expiresAt'])
			->whereStructure($eStructure)
			->whereType(Invite::MEMBER)
			->whereStatus(Invite::PENDING)
			->whereMemberRole($eRole)
			->whereEmail(NULL)
			->whereLimit(NULL)
			->whereMemberSection($eSection->empty() ? NULL : $eSection)
			->or(
				fn() => $this->whereExpiresAt(NULL),
				fn() => $this->whereExpiresAt('>=', \Clock::date())
			)
			->sort(['id' => SORT_ASC])
			->get();

	}

	/**
	 * Les liens encore valables d'un réseau, un par rôle et sous-groupe, pour le panneau qui les copie : celui que
	 * `getLinkByStructure()` rend, et à défaut un lien au nombre d'usages limité.
	 */
	public static function getLinksByStructure(Structure $eStructure): \Collection {

		$cInvite = self::applyValid(Invite::model())
			->select(Invite::getSelection())
			->where('m1.structure', $eStructure)
			->where('m1.type', Invite::MEMBER)
			->where('m1.email', NULL)
			->sort(['m1.id' => SORT_ASC])
			->getCollection()
			->find(fn(Invite $eInvite) => $eInvite->acceptMemberRole());

		$cInviteLink = new \Collection();

		foreach($cInvite as $eInvite) {

			$combination = $eInvite->getCombination();

			if(
				$cInviteLink->offsetExists($combination) === FALSE or
				($cInviteLink[$combination]['limit'] !== NULL and $eInvite['limit'] === NULL)
			) {
				$cInviteLink[$combination] = $eInvite;
			}

		}

		return $cInviteLink;

	}

	/**
	 * Le rôle que donne le lien d'un groupe, celui de son public ordinaire. Vide quand le groupe n'a pas
	 * de tel public, donc pas de lien.
	 */
	private static function getLinkRole(Structure $eStructure): Role {

		$roles = $eStructure->getAudienceRoles();

		if(array_key_exists('member', $roles) === FALSE) {
			return new Role();
		}

		return RoleLib::getOne($eStructure, $roles['member']);

	}

	/**
	 * Le lien d'un rôle et d'un sous-groupe, celui qui existe ou un neuf. Ils se jugent avant qu'on cherche le lien : celui
	 * d'un rôle qui demande une adresse ne se rend pas, même déjà écrit.
	 */
	public static function createLinkByStructure(Structure $eStructure, Role $eRole = new Role(), Section $eSection = new Section()): Invite {

		if($eRole->empty()) {
			$eRole = self::getLinkRole($eStructure);
		}

		if($eRole->empty()) {
			throw new \NotExpectedAction('Ce groupe n\'a pas de rôle de membre, il ne propose pas de lien');
		}

		$fw = new \FailWatch();

		$eInviteNew = new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'used' => 0,
			'limit' => NULL,
			'expiresAt' => NULL,
			'cRole' => RoleLib::getByStructure($eStructure),
			'cSection' => SectionLib::getByStructure($eStructure, onlyOpen: TRUE)
		]);

		$eInviteNew->build(['memberRole', 'memberSection', 'email'], [
			'memberRole' => $eRole['id'],
			'memberSection' => $eSection->empty() ? '' : $eSection['id'],
			'email' => ''
		]);

		if($eInviteNew->acceptCreate() === FALSE) {
			Invite::fail('closed', [$eStructure]);
		}

		$fw->validate();

		Invite::model()->beginTransaction();

		Structure::model()->lockForUpdate($eStructure);

		$eInvite = self::getLinkByStructure($eStructure, $eRole, $eSection);

		if($eInvite->empty()) {
			$eInvite = $eInviteNew;
			self::create($eInvite);
		}

		Invite::model()->commit();

		return $eInvite;

	}

	/**
	 * Les invitations qui attendent encore quelqu'un à ce rôle (`applyWaiting()`) : un lien qui a servi n'y compte plus.
	 */
	public static function countMembersByRoleFqn(Structure $eStructure, string $fqn): int {

		return self::applyWaiting(Invite::model(), $eStructure)
			->join(Role::model(), 'm1.memberRole = m2.id')
			->where('m2.fqn', $fqn)
			->count();

	}

	public static function getWaitingByRoleFqn(Structure $eStructure, string $fqn): \Collection {

		return self::applyWaiting(Invite::model(), $eStructure)
			->join(Role::model(), 'm1.memberRole = m2.id')
			->select(['email', 'createdAt'])
			->where('m2.fqn', $fqn)
			->sort(['m1.createdAt' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Une invitation attend tant que personne ne s'en est servi : en cours, jamais utilisée, ni épuisée
	 * ni expirée. Un lien reste en cours après chaque arrivée (`accept()`), et sans limite il ne
	 * s'épuise jamais : compté tant qu'il est en cours, il attendrait pour toujours. Une invitation
	 * expirée sort dès le lendemain de sa date, sans attendre son nettoyage (`clean()`). Dans un réseau, une personne déjà
	 * membre n'a plus à répondre (`getMemberSql()`).
	 *
	 * Les conditions portent l'alias `m1.`, les lectures joignant le rôle.
	 */
	private static function applyWaiting(InviteModel $mInvite, Structure $eStructure): InviteModel {

		return self::applyValid($mInvite)
			->where('m1.structure', $eStructure)
			->where('m1.type', Invite::MEMBER)
			->where('m1.used', 0)
			->where('NOT '.self::getMemberSql(), if: $eStructure->isNetwork());

	}

	/**
	 * L'adresse de l'invitation est-elle celle d'un membre : la personne est entrée par un lien, et son invitation reste,
	 * pour que l'e-mail reçu la mène encore au réseau. Les deux colonnes ignorent la casse, comme `Invite::acceptEmail()`.
	 */
	private static function getMemberSql(): \Sql {

		return new MemberModel()
			->join(new \user\UserModel(), 's1.user = s2.id')
			->where('s1.structure', new \Sql('m1.structure'))
			->where('s1.role', '!=', NULL)
			->where('s2.email', new \Sql('m1.email'))
			->existsSql();

	}

	/**
	 * Une invitation qui peut encore être acceptée, la règle de `Invite::isValid()`.
	 */
	private static function applyValid(InviteModel $mInvite): InviteModel {

		return $mInvite
			->where('m1.status', Invite::PENDING)
			->or(
				fn() => $this->where('m1.limit', NULL),
				fn() => $this->where('m1.limit', '>', new \Sql('m1.used')),
			)
			->or(
				fn() => $this->where('m1.expiresAt', NULL),
				fn() => $this->where('m1.expiresAt', '>=', \Clock::date()),
			);

	}

	/**
	 * Les invitations encore valables qui attendent ce compte. Une invitation par adresse se retrouve
	 * par celle du compte ; une invitation par lien n'en porte aucune, et seule sa clé, que la personne
	 * a eue en main, la retrouve.
	 *
	 * La clé reçue suit le frein de `getByKey()` : un poste qui en essaie trop d'inconnues ne trouve plus que les
	 * invitations de son adresse. Une clé qui a servi reste connue, et ne compte pas.
	 */
	public static function getValidByUser(\user\User $eUser, ?string $key = NULL): \Collection {

		if($key === '' or \user\ThrottleLib::acceptInvite() === FALSE) {
			$key = NULL;
		}

		if(
			$key !== NULL and
			Invite::model()->whereKey($key)->exists() === FALSE
		) {
			\user\ThrottleLib::failInvite();
			$key = NULL;
		}

		$cInvite = Invite::model()
			->select(Invite::getSelection())
			->whereEmail($eUser['email'], if: $key === NULL)
			->or(
				fn() => $this->whereEmail($eUser['email']),
				fn() => $this->whereKey($key)->whereEmail(NULL),
				if: $key !== NULL
			)
			->whereStatus(Invite::PENDING)
			->or(
				fn() => $this->whereExpiresAt(NULL),
				fn() => $this->whereExpiresAt('>=', new \Sql('CURDATE()')),
			)
			->or(
				fn() => $this->whereLimit(NULL),
				fn() => $this->whereLimit('>', new \Sql(Invite::model()->field('used'))),
			)
			->getCollection()
			->find(fn(Invite $eInvite) => $eInvite->acceptMemberRole());

		self::fillShop($cInvite);

		return $cInvite;

	}

	/**
	 * L'invitation d'un réseau d'où part la création d'une ferme, tant qu'elle vaut pour ce compte : la page qui la crée n'en
	 * porte que la clé.
	 */
	public static function getNetworkByUser(\user\User $eUser, string $key): Invite {

		return self::getValidByUser($eUser, $key)->find(
			fn(Invite $eInvite) => $eInvite['key'] === $key and $eInvite->isNetworkMember(),
			limit: 1,
			default: new Invite()
		);

	}

	public static function getMembersByStructure(Structure $eStructure): \Collection {

		return Invite::model()
			->select(Invite::getSelection())
			->whereType(Invite::MEMBER)
			->whereStatus(Invite::PENDING)
			->whereStructure($eStructure)
			->sort([
				'createdAt' => SORT_ASC
			])
			->getCollection();

	}

	/**
	 * Les invitations de membre envoyées à une adresse qui attendent encore leur réponse
	 * (`applyWaiting()`), les plus anciennes d'abord. Un lien à partager n'y entre pas : personne ne
	 * l'a reçu, il n'attend la réponse de personne, et il reste en cours après chaque arrivée.
	 *
	 * `$onlyLate` ne garde que celles envoyées ou renvoyées (`resend()`) depuis au moins
	 * `StructureSetting::INVITE_UNANSWERED_DAYS` jours.
	 */
	public static function getWaitingAddressedByStructure(Structure $eStructure, bool $onlyLate = FALSE): \Collection {

		return self::applyWaiting(Invite::model(), $eStructure)
			->select(Invite::getSelection())
			->where('m1.email', '!=', NULL)
			->where('m1.createdAt', '<', fn() => date('Y-m-d', strtotime(\Clock::date().' - '.(StructureSetting::INVITE_UNANSWERED_DAYS - 1).' DAY')), if: $onlyLate)
			->sort(['m1.createdAt' => SORT_ASC, 'm1.id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Une invitation expirée ou épuisée garde son statut jusqu'à son nettoyage (`clean()`) sans plus pouvoir être
	 * acceptée : elle n'empêche pas d'inviter de nouveau la même adresse.
	 */
	public static function existsValidByEmail(Structure $eStructure, string $email, Invite $eInviteExcept): bool {

		return self::applyValid(Invite::model())
			->where('m1.structure', $eStructure)
			->where('m1.email', $email)
			->where('m1.id', '!=', fn() => $eInviteExcept, if: $eInviteExcept->notEmpty())
			->exists();

	}

	/**
	 * L'invitation en cours à l'adresse du compte d'une personne à qui l'on a retiré tout rôle : elle ne désigne
	 * pas son adhésion gardée, que l'acceptation retrouve seule (`acceptMember()`).
	 */
	public static function getPendingByEmail(Structure $eStructure, string $email): Invite {

		return Invite::model()
			->select(Invite::getSelection())
			->whereType(Invite::MEMBER)
			->whereStructure($eStructure)
			->whereEmail($email)
			->whereStatus(Invite::PENDING)
			->or(
				fn() => $this->whereExpiresAt(NULL),
				fn() => $this->whereExpiresAt('>=', \Clock::date())
			)
			->get();

	}

	/**
	 * Les invitations en cours, puis les terminées. Une invitation épuisée ou expirée reste lisible
	 * jusqu'à son nettoyage (`clean()`), sous son propre intitulé : sous « Les invitations en cours »,
	 * elle ferait mentir le titre, et le compteur des invitations en attente (`applyWaiting()`) l'a
	 * déjà écartée. Celle d'une personne entrée dans le réseau par un autre chemin les rejoint.
	 */
	public static function splitFinished(\Collection $cInvite): array {

		self::fillMember($cInvite);

		return [
			$cInvite->find(fn(Invite $eInvite) => $eInvite->isValid() and $eInvite['isMember'] === FALSE),
			$cInvite->find(fn(Invite $eInvite) => $eInvite->isValid() === FALSE or $eInvite['isMember'])
		];

	}

	/**
	 * Dit de chaque invitation d'une liste, toutes de la même structure, si son adresse est déjà celle d'un membre du réseau,
	 * en une lecture. Ailleurs, la question ne se pose pas : un membre d'une AMAP accepte une invitation de producteur.
	 */
	public static function fillMember(\Collection $cInvite): void {

		$eStructure = $cInvite->empty() ? new Structure() : $cInvite->first()['structure'];

		$cInviteMember = ($eStructure->notEmpty() and $eStructure->isNetwork())
			? Invite::model()
				->select('id')
				->where('m1.id', 'IN', $cInvite->getIds())
				->where(self::getMemberSql())
				->getCollection(index: 'id')
			: new \Collection();

		$cInvite->map(fn(Invite $eInvite) => $eInvite['isMember'] = $cInviteMember->offsetExists($eInvite['id']));

	}

	/**
	 * Les invitations à administrer qui attendent encore quelqu'un (`applyWaiting()`) : un lien qui a servi n'y compte plus.
	 */
	public static function countAdminsByStructure(Structure $eStructure): int {

		return self::applyWaiting(Invite::model(), $eStructure)
			->join(Role::model(), 'm1.memberRole = m2.id')
			->where('m2.admin', TRUE)
			->count();

	}

	/**
	 * L'invitation que porte une clé. La clé vaut preuve à elle seule : un poste qui en essaie trop
	 * d'inconnues ne lit plus rien, même une clé juste, le temps de la fenêtre. Une clé vide n'est pas
	 * un essai, la page s'ouvre aussi sans elle. Le lien d'un rôle qui demande une adresse s'ouvre comme
	 * une invitation retirée (`Invite::acceptMemberRole()`).
	 */
	public static function getByKey(string $key, bool $onlyPending = TRUE): Invite {

		if(\user\ThrottleLib::acceptInvite() === FALSE) {
			return new Invite();
		}

		// L'invitation est une ligne de la structure qui invite, lue sous une autre ou sous aucune, par sa clé, secrète,
		// avec le rôle qu'elle donne, joint par la sélection, et la boutique se lit chez cette structure
		$eInvite = Invite::model()
			->select(Invite::getSelection())
			->whereKey($key)
			->whereStatus(Invite::PENDING, if: $onlyPending)
			->get();

		if($eInvite->empty() and $key !== '') {
			\user\ThrottleLib::failInvite();
		}

		if(
			$onlyPending and
			$eInvite->notEmpty() and
			$eInvite->acceptMemberRole() === FALSE
		) {
			return new Invite();
		}

		self::fillShop(new \Collection([$eInvite]));

		return $eInvite;

	}

	/**
	 * L'invitation qu'une adhésion a acceptée, par la clé qu'elle garde (`acceptMember()`), dans la structure de
	 * l'adhésion et quel que soit son état. Sans le frein de `getByKey()` : la clé vient de la base, pas d'un poste.
	 */
	public static function getByMember(Member $eMember): Invite {

		$eMember->expects(['structure', 'inviteKey']);

		if($eMember['inviteKey'] === NULL) {
			return new Invite();
		}

		return Invite::model()
			->select(['email'])
			->whereKey($eMember['inviteKey'])
			->whereStructure($eMember['structure'])
			->get();

	}

	/**
	 * La boutique où une invitation de producteur fait entrer, que ses écrans et ses e-mails nomment :
	 * elle vit dans la commercialisation (`eShop`).
	 */
	public static function fillShop(\Collection $cInvite): void {

		if(
			StructureSetting::hasCommercialisationApp() and
			$cInvite->contains(fn(Invite $eInvite) => $eInvite->notEmpty() and $eInvite['type'] === Invite::PRODUCER)
		) {
			\shop\ShopInviteLib::fillShopByInvites($cInvite);
		}

	}

	/**
	 * L'adresse d'une invitation Producteur d'AMAP est-elle déjà celle d'une personne de l'équipe de
	 * l'AMAP : `acceptMember()` lui laisse alors son rôle, et l'e-mail ne lui annonce pas celui de
	 * l'invitation.
	 */
	public static function fillAmapMember(Invite $eInvite): void {

		if($eInvite->isAmapProducer() === FALSE) {
			return;
		}

		$eUser = \user\UserLib::getByEmail($eInvite['email'], ['id']);

		$eInvite['isMember'] = (
			$eUser->notEmpty() and
			MemberLib::isMember($eUser, $eInvite['structure'])
		);

	}

	/**
	 * La structure que l'adresse de l'accueil désigne participe-t-elle à la boutique de l'invitation.
	 */
	public static function matchProducer(Invite $eInvite, Structure $eStructureProducer): bool {

		if(StructureSetting::hasCommercialisationApp() === FALSE) {
			return FALSE;
		}

		return \shop\ShareLib::match($eInvite['eShop'], $eStructureProducer);

	}

	/**
	 * L'invitation dont la clé a été collée telle qu'elle a été reçue : le lien entier, qui la porte
	 * dans `?key=`, ou la clé seule.
	 */
	public static function getByKeyPasted(string $pasted): Invite {

		$key = (preg_match('/[?&]key=([^&#]+)/', $pasted, $match) === 1) ? urldecode($match[1]) : $pasted;

		return self::getByKey($key);

	}

	public static function create(Invite $e): void {

		$e->expects([
			'type',
			'structure' => ['name', 'type']
		]);

		$e->add([
			'sendMail' => TRUE
		]);

		Invite::model()->beginTransaction();

		// La fiche d'un client invité vit dans la commercialisation : c'est elle qui dit si la fiche
		// s'invite encore, et qui efface les invitations qu'elle avait
		if(
			$e['type'] === Invite::CUSTOMER and
			(
				StructureSetting::hasCommercialisationApp() === FALSE or
				\selling\CustomerInviteLib::prepareInvite($e) === FALSE
			)
		) {
			Invite::model()->commit();
			return;
		}

		// Une AMAP pleine n'invite plus de producteur. Le rôle bâti ne porte que son id, d'où la comparaison
		// au rôle Producteur de l'AMAP plutôt que `Invite::isAmapProducer()`, qui lit son `fqn`.
		// L'acceptation refuse encore, sous verrou (`\amap\ProducerLib::create()`) : une invitation envoyée
		// avant que l'AMAP soit pleine, ou par un lien, peut y arriver après
		if(
			$e['type'] === Invite::MEMBER and
			$e['structure']->isAmap() and
			StructureSetting::hasCommercialisationApp() and
			$e['memberRole']->notEmpty() and
			RoleLib::getOne($e['structure'], 'producer')->is($e['memberRole']) and
			\amap\ProducerLib::isFull($e['structure'])
		) {
			\amap\Producer::fail('full');
			Invite::model()->commit();
			return;
		}

		try {

			// Une fiche client, un import ou une relance posent l'adresse sans passer par build() :
			// l'adresse d'une invitation s'écrit en minuscules sur toutes les voies, comme celle d'un compte
			if($e['email'] !== NULL) {
				$e['email'] = mb_strtolower($e['email']);
			}

			Invite::model()->insert($e);

			match($e['type']) {
				Invite::CUSTOMER => \selling\CustomerInviteLib::createByInvite($e),
				Invite::PRODUCER => \shop\ShopInviteLib::createByInvite($e),
				Invite::MEMBER => \network\PersonLib::restoreByInvite($e)
			};

			if(
				$e['email'] !== NULL and
				$e['sendMail']
			) {
				self::send($e);
			}

		}
		catch(\DuplicateException) {

			Invite::fail('duplicateKey');

		}

		Invite::model()->commit();

	}

	/**
	 * Les adresses d'une zone de texte, séparées par une virgule, un point-virgule, une espace ou un
	 * retour à la ligne, sans adresse répétée.
	 *
	 * La casse se replie ici pour le seul dédoublonnage : c'est `build()` qui écrit l'adresse.
	 *
	 * @return string[]
	 */
	public static function splitEmails(string $emailsPosted): array {

		$emails = [];

		foreach(preg_split('/[\s,;]+/', $emailsPosted) as $email) {

			if($email !== '') {
				$emails[mb_strtolower($email)] = $email;
			}

		}

		return array_values($emails);

	}

	/**
	 * Une invitation par adresse d'une liste, au même rôle, que `createCollection()` écrit ensuite. Une
	 * adresse écrite deux fois n'en fait qu'une : l'étape `duplicate` de `build()` ne voit que les
	 * invitations déjà en base, pas sa voisine dans la même liste. Chaque refus d'adresse se range sous
	 * la zone de texte, seul champ d'adresse du formulaire.
	 *
	 * La date d'expiration ne se demande qu'au bureau d'une AMAP (`$input`) : elle se lit une fois pour toute la
	 * liste, une date passée ne disant son refus qu'une fois. Ailleurs, l'invitation n'expire pas. Le sous-groupe vaut
	 * lui aussi pour toute la liste, et son refus passe avant celui des adresses.
	 */
	public static function prepareCollection(Structure $eStructure, Role $eRole, string $emailsPosted, array $input = [], Section $eSection = new Section()): \Collection {

		$emails = self::splitEmails($emailsPosted);

		// Avant tout `build()`, dont l'étape `duplicate` lit la base une fois par adresse.
		if(count($emails) > StructureSetting::INVITE_START_LIMIT) {
			Invite::fail('emails.limit');
			return new \Collection();
		}

		$cRole = RoleLib::getByStructure($eStructure);
		$cSection = SectionLib::getByStructure($eStructure, onlyOpen: TRUE);

		$eInviteExpires = new Invite([
			'expiresAt' => NULL
		]);

		if(
			$eRole['admin'] and
			$eStructure->isAmap()
		) {
			$eInviteExpires->build(['expiresAt'], $input);
		}

		if($emails === []) {
			return new \Collection();
		}

		$inputRole = [
			'memberRole' => $eRole['id'],
			'memberSection' => $eSection->empty() ? '' : $eSection['id']
		];

		$fw = new \FailWatch();

		// Le rôle et le sous-groupe se jugent avec la première adresse, un administrateur ne s'invitant pas sans elle
		new Invite([
			'structure' => $eStructure,
			'type' => Invite::MEMBER,
			'email' => $emails[0],
			'cRole' => $cRole,
			'cSection' => $cSection
		])->build(['memberRole', 'memberSection'], $inputRole);

		$fw->validate();

		$cInvite = new \Collection();

		foreach($emails as $email) {

			$eInvite = new Invite([
				'structure' => $eStructure,
				'type' => Invite::MEMBER,
				'cRole' => $cRole,
				'cSection' => $cSection,
				'expiresAt' => $eInviteExpires['expiresAt']
			]);

			$eInvite->build(['memberRole', 'memberSection', 'email', 'limit'], $inputRole + [
				'email' => $email
			], new \PropertyList()->setWrapper(fn(string $property): string => ($property === 'email') ? 'emails' : $property));

			$cInvite[] = $eInvite;

		}

		// L'état de la structure vaut pour toute la liste : un refus suffit.
		if($cInvite->notEmpty() and $cInvite->first()->acceptCreate() === FALSE) {
			Invite::fail('closed', [$eStructure]);
		}

		return $cInvite;

	}

	/**
	 * Tout ou rien : une invitation que `create()` refuse (une AMAP qui n'accueille plus de producteur,
	 * un code tiré deux fois) défait les autres, et les e-mails ne partent qu'une fois toutes écrites.
	 */
	public static function createCollection(\Collection $cInvite): void {

		$fw = new \FailWatch();

		Invite::model()->beginTransaction();

			foreach($cInvite as $eInvite) {
				$eInvite['sendMail'] = FALSE;
				self::create($eInvite);
			}

			$fw->validate(onKo: fn(\FailWatch $fw) => Invite::model()->rollBack());

		Invite::model()->commit();

		foreach($cInvite as $eInvite) {
			self::send($eInvite);
		}

	}

	/**
	 * Dit à la page de l'invitation si le compte connecté est déjà celui d'une autre fiche client de la structure.
	 */
	public static function prepareCustomer(Invite $e, \user\User $eUser): void {

		if($e->notEmpty()) {
			$e['customerLinked'] = self::isCustomerLinkedElsewhere($e, $eUser);
		}

	}

	/**
	 * Les invitations que le compte peut accepter : celle d'une seconde fiche client de la même structure reste en
	 * attente sans lui être proposée (`validateJoin()`).
	 */
	public static function filterCustomerLinked(\Collection $cInvite, \user\User $eUser): \Collection {

		return $cInvite->find(fn(Invite $eInvite) => self::isCustomerLinkedElsewhere($eInvite, $eUser) === FALSE);

	}

	/**
	 * Les invitations sans celles d'un réseau que le compte connecté a déjà rejoint, par un lien ou par une autre invitation :
	 * leur page le renvoie au réseau, et il n'aurait nulle part où les refuser.
	 */
	public static function filterNetworkJoined(\Collection $cInvite): \Collection {

		return $cInvite->find(fn(Invite $eInvite) => ($eInvite->isNetworkMember() and $eInvite->isJoined()) === FALSE);

	}

	public static function validateJoin(Invite $eInvite, ?string $wrapper = NULL): void {

		if(
			$eInvite->empty() or
			$eInvite['status'] !== Invite::PENDING or
			$eInvite->acceptMemberRole() === FALSE
		) {
			Invite::fail('invalidKey', wrapper: $wrapper);
			return;
		}

		if($eInvite->acceptExpired() === FALSE) {
			Invite::fail('invalidExpired', [$eInvite['structure']], $wrapper);
			return;
		}

		if($eInvite->acceptStructureActive() === FALSE) {
			Invite::fail($eInvite['structure']->isAmap() ? 'amapClosed' : 'structureClosed', [$eInvite['structure']], $wrapper);
			return;
		}

		if(
			$eInvite->acceptLimit() === FALSE
		) {
			Invite::fail('invalidLimit', [$eInvite['structure']], $wrapper);
		}

		$eUserOnline = \user\ConnectionLib::getOnline();

		if($eInvite->acceptEmail($eUserOnline['email']) === FALSE) {
			Invite::fail('invalidEmail', wrapper: $wrapper);
		}

		if($eInvite->isJoined()) {
			Invite::fail('alreadyJoined', [$eInvite['structure']], $wrapper);
		}

		// Un compte déjà rattaché à une autre fiche client de la structure : `associateUser()` tairait le doublon, et
		// l'invitation partirait consommée, e-mail compris, sans rien avoir rattaché. La fiche invitée le dit à la
		// structure, qui seule peut fusionner (`CustomerUi::getRecordAccount()`).
		if(self::isCustomerLinkedElsewhere($eInvite, $eUserOnline)) {
			Invite::fail('customerLinked', [$eInvite['structure']], $wrapper);
		}

	}

	public static function resend(Invite $e): void {

		$e['createdAt'] = new \Sql('NOW()');

		Invite::model()
			->select(['createdAt'])
			->update($e);

		self::send($e);

	}

	public static function send(Invite $e): void {

		// Relue en base : `build()` ne pose d'une propriété déléguée que l'identifiant posté, et le
		// message d'un producteur d'AMAP se choisit sur le rôle entier.
		$eInvite = Invite::model()
			->select(Invite::getSelection())
			->whereId($e['id'])
			->get();

		self::fillShop(new \Collection([$eInvite]));
		self::fillAmapMember($eInvite);

		$content = InviteUi::getInviteMail($eInvite);

		\main\MailLib::getInstance()
			->setStructure($eInvite['structure'])
			->setTo($eInvite['email'])
			->setContent(...$content)
			->send();

	}

	/**
	 * Quelles fermes à partager n'ont pas de lieu, et le système sur lequel le formulaire d'entrée le
	 * demande : l'écran et `preparePlace()` lisent la même réponse.
	 */
	public static function fillPlaced(Invite $eInvite): void {

		$eInvite['eSystemPlace'] = new System();

		foreach($eInvite['cStructureShareable'] as $eStructureShareable) {

			$eStructureShareable['isPlaced'] = ($eStructureShareable['eSystem']['placeLngLat'] !== NULL);

			if($eStructureShareable['isPlaced'] === FALSE and $eInvite['eSystemPlace']->empty()) {
				$eInvite['eSystemPlace'] = $eStructureShareable['eSystem'];
			}

		}

	}

	public static function preparePlace(Structure $eStructureProducer, array $input): System {

		// ⚠️ Le champ du lieu est posté même masqué, quand la ferme cochée est déjà située :
		// c'est le lieu en base qui décide, jamais la présence du champ.
		if(
			$eStructureProducer['isPlaced'] or
			($input['place'] ?? '') === ''
		) {
			return new System();
		}

		$eSystem = $eStructureProducer['eSystem'];
		$eSystem->build(['place', 'placeLngLat'], $input);

		return $eSystem;

	}

	/**
	 * La structure qu'un producteur invité dans une AMAP rattache, lue dans le formulaire d'entrée
	 * par l'AMAP, qui refuse le formulaire s'il est invalide.
	 */
	public static function buildInviteAmapProducer(Invite $eInvite, array $input): Structure {
		return \amap\ProducerLib::buildByInvite($eInvite, $input);
	}

	/**
	 * Un compte qui a déjà sa fiche client dans la structure n'en reçoit pas une seconde par invitation.
	 */
	public static function existsCustomerUser(Structure $eStructure, \user\User $eUser): bool {

		if(StructureSetting::hasCommercialisationApp() === FALSE) {
			return FALSE;
		}

		return \selling\CustomerLib::getByUserAndStructure($eUser, $eStructure)->notEmpty();

	}

	/**
	 * L'inscription par une invitation prend le type de la fiche qu'elle rattache pour un client, et celui du rôle invité pour
	 * un réseau : un producteur, ou l'accompagnement pour l'équipe et les encadrants. Le type se lit ici, à l'affichage comme
	 * à l'envoi, jamais dans la requête.
	 */
	public static function prepareSignUp(Invite $eInvite, \user\User $eUser): void {

		if($eInvite->isNetworkMember()) {

			$isProducer = $eInvite->invitesProducer();

			$eUser->merge([
				'roleCustomer' => FALSE,
				'roleProducer' => $isProducer,
				'roleConsultant' => ($isProducer === FALSE),
				'roleTeacher' => FALSE
			]);

		}

		if(
			StructureSetting::hasCommercialisationApp() and
			$eInvite['type'] === Invite::CUSTOMER
		) {
			$eUser['type'] = \selling\CustomerInviteLib::getCustomerByInvite($eInvite)['type'];
		}

	}

	/**
	 * Ce que l'accueil qui suit l'acceptation montre de l'invitation : `$eStructureProducer` vient de
	 * l'adresse, et seul ce qui le relie à l'invitation est retenu. L'adhérent d'une AMAP y lit que son
	 * adhésion manque avant d'entrer (2026-12-21).
	 */
	public static function prepareWelcome(Invite $eInvite, Structure $eStructureProducer, \user\User $eUser): void {

		if(StructureSetting::hasCommercialisationApp()) {

			$eInvite['eProducer'] = $eStructureProducer->empty()
				? new \amap\Producer()
				: \amap\ProducerLib::getByAmapAndProducer($eInvite['structure'], $eStructureProducer, $eUser);

			$eCustomer = ($eInvite['type'] === Invite::CUSTOMER and $eInvite['structure']->isAmap())
				? \selling\CustomerInviteLib::getCustomerByInvite($eInvite)
				: new \selling\Customer();

			$eInvite['membershipMissing'] = (
				$eCustomer->notEmpty() and
				\amap\SubscriptionLib::isMembershipMissing($eInvite['structure'], $eCustomer)
			);

		}

	}

	public static function prepareTos(Invite $eInvite, \user\User $eUser): void {

		if($eInvite->empty()) {
			return;
		}

		$eInvite['tosRequired'] = (
			\user\UserSetting::TOS_URL !== NULL and
			$eInvite['type'] === Invite::MEMBER and
			$eUser->notEmpty() and
			\user\TosLib::hasAccepted($eUser) === FALSE
		);

	}

	public static function prepareShare(Invite $eInvite): void {

		if($eInvite->empty()) {
			return;
		}

		$eInvite['cStructureShareable'] = new \Collection();
		$eInvite['eStructureProducer'] = new Structure();
		$eInvite['eCommunity'] = new Community();
		$eInvite['members'] = 0;
		$eInvite['hasProducer'] = FALSE;
		$eInvite['eSystemPlace'] = new System();
		$eInvite['eUser'] = new \user\User();
		$eInvite['cStructureJoinable'] = new \Collection();
		$eInvite['audienceBringing'] = Community::MEMBER;

		// Le rattachement d'un producteur invité dans une AMAP se prépare chez elle
		if(StructureSetting::hasCommercialisationApp()) {
			\amap\ProducerLib::prepareByInvite($eInvite);
		}

		if($eInvite['type'] === Invite::PRODUCER) {

			$eUser = \user\ConnectionLib::getOnline();
			$eInvite['eUser'] = $eUser;

			if($eUser->empty()) {
				return;
			}

			$eInvite['cStructureJoinable'] = \shop\ShareLib::getJoinableByUser($eInvite['eShop'], $eUser);
			$eInvite['hasProducer'] = StructureLib::hasProducerByUser($eUser);

			return;

		}

		if($eInvite['type'] !== Invite::MEMBER) {
			return;
		}

		$eStructure = $eInvite['structure'];

		$eUser = \user\ConnectionLib::getOnline();

		if($eUser->empty()) {
			return;
		}

		if($eInvite->isAmapProducer()) {
			return;
		}

		// L'acceptation refuserait la ferme choisie, et un membre la partage depuis le groupe.
		if($eInvite->isJoined()) {
			return;
		}

		if($eStructure->acceptGroupStructure() === FALSE) {
			return;
		}

		$eInvite['cStructureShareable'] = StructureLib::getShareableByUser($eUser, $eStructure);

		SystemLib::fillStructures($eInvite['cStructureShareable']);

		self::fillPlaced($eInvite);

		$eInvite['hasProducer'] = StructureLib::hasProducerByUser($eUser);
		$eInvite['eCommunity'] = CommunityLib::getByStructure($eStructure);

		if($eInvite['memberRole']->notEmpty()) {
			$eInvite['audienceBringing'] = CommunityRightLib::getAudience(RoleLib::getById($eInvite['memberRole']['id'], ['fqn']));
		}

		$eInvite['members'] = MemberLib::countByStructure($eStructure);

	}

	public static function getNotifyEmails(Invite $e, \user\User $eUserJoining): array {

		$emails = [];

		foreach(MemberLib::getAdminsByStructure($e['structure']) as $eMember) {

			if(
				$eMember['user']->is($eUserJoining) === FALSE and
				$eMember['user']['email'] !== NULL
			) {
				$emails[] = $eMember['user']['email'];
			}

		}

		return $emails;

	}

	/**
	 * `$signedUp` dit que le compte vient d'être créé pour accepter l'invitation : l'e-mail d'un client
	 * annonce alors son compte, celui d'un compte déjà inscrit ses commandes retrouvées.
	 */
	public static function accept(Invite $e, \user\User $eUser, Structure $eStructureProducer = new Structure(), ?array $rights = NULL, bool $signedUp = FALSE): bool {

		$e->expects([
			'type', 'status', 'member',
			'structure' => ['name', 'type']
		]);

		if($eUser->empty()) {
			return FALSE;
		}

		$eUser->expects(['email']);

		// Refusé avant d'ouvrir, rien n'étant écrit : rollBack() viderait toute la pile, transaction de l'appelant comprise
		if($eStructureProducer->empty()) {

			if($e['type'] === Invite::PRODUCER) {
				Invite::fail('structureProducer.check');
				return FALSE;
			}

			if(
				$e['type'] === Invite::MEMBER and
				$e->isAmapProducer()
			) {
				\amap\Producer::fail('producer.check');
				return FALSE;
			}

		}

		// Ici et non dans les seules pages : l'inscription accepte l'invitation sans passer par `validateJoin()`
		if($e->acceptStructureActive() === FALSE) {
			Invite::fail($e['structure']->isAmap() ? 'amapClosed' : 'structureClosed', [$e['structure']]);
			return FALSE;
		}

		// Le passé de la personne sans compte que l'invitation désigne passe au compte, dans la base de la
		// structure : elle s'ouvre avant la transaction, où la migration qui peut y jouer ne joue pas, un DDL
		// la validant.
		if($e['member']->notEmpty()) {
			StructureLib::connectDatabase(StructureLib::getById($e['structure'], ['id', 'type', 'version']));
		} else if(
			$e['type'] === Invite::CUSTOMER or
			($e['type'] === Invite::MEMBER and $e->isAmapProducer())
		) {
			// La fiche du client que l'invitation rattache au compte, ou le rattachement du producteur à l'AMAP, sont des
			// lignes de la structure de l'invitation : elle s'ouvre sans migrer, la preuve étant celle de chaque appelant
			// (la clé de l'invitation, ou l'adresse du compte), jamais un droit sur la structure.
			StructureLib::connectDatabase(StructureLib::getById($e['structure'], ['id', 'type', 'version']), migrate: FALSE);
		}

		$cRoleEmail = ($e['type'] === Invite::MEMBER)
			? RoleLib::getByStructure($e['structure'])->find(fn(Role $eRole) => $e->requiresEmail($eRole))
			: new \Collection();

		Invite::model()->beginTransaction();

		$affected = Invite::model()
			->whereId($e['id'])
			->whereStatus(Invite::PENDING)
			->or(
				fn() => $this->whereEmail(NULL),
				fn() => $this->whereEmail($eUser['email']),
			)
			// Le lien d'un rôle qui demande une adresse ne fait entrer personne, quelle que soit la page qui l'accepte
			->or(
				fn() => $this->whereEmail('!=', NULL),
				fn() => $this->whereMemberRole('NOT IN', $cRoleEmail),
				if: $cRoleEmail->notEmpty()
			)
			->or(
				fn() => $this->whereExpiresAt(NULL),
				fn() => $this->whereExpiresAt('>=', new \Sql('CURDATE()')),
			)
			->or(
				fn() => $this->whereLimit(NULL),
				fn() => $this->whereLimit('>', new \Sql(Invite::model()->field('used'))),
			)
			->update([
				'used' => new \Sql(Invite::model()->field('used').' + 1'),
				'lastUsedAt' => new \Sql('CURRENT_DATE')
			]);

		if($affected) {

			$fw = new \FailWatch();

			// Une invitation Producteur fait entrer une structure sur une boutique, pas une personne dans la
			// structure de la propriétaire : elle ne crée donc aucun `Member`, et l'invité garde ses droits
			// chez lui. `joinShared()` avale un doublon sans rien dire, ce qui laisse passer deux personnes
			// de la même structure qui acceptent la même invitation
			match($e['type']) {
				Invite::CUSTOMER => self::acceptCustomer($e, $eUser),
				Invite::MEMBER => self::acceptMember($e, $eUser, $eStructureProducer, $rights),
				// La structure qui entre sur la boutique est une des structures du compte, et sa participation s'écrit sous
				// celle de l'invitation
				Invite::PRODUCER => \shop\ShopLib::joinShared($e['eShop'], $eStructureProducer)
			};

			if($fw->ok()) {

				switch($e['type']) {

					case Invite::CUSTOMER :
						$content = InviteUi::getAcceptCustomerMail($e, $eUser, $signedUp);

						\main\MailLib::getInstance()
							->setTo($e['email'])
							->setContent(...$content)
							->send();
						break;

					// L'arrivée dans un groupe ne s'annonce pas par e-mail (décidé le 2026-11-30)
					case Invite::MEMBER :
						if(
							$e['notifyEmail'] and
							$e['structure']->isCommunity() === FALSE
						) {

							$content = InviteUi::getNewMemberMail($e, $eUser);

							foreach(self::getNotifyEmails($e, $eUser) as $email) {

								\main\MailLib::getInstance()
									->setTo($email)
									->setContent(...$content)
									->send();

							}

						}
						break;

					case Invite::PRODUCER :
						if($e['notifyEmail']) {

							$content = InviteUi::getNewProducerMail($e, $eStructureProducer);

							foreach(self::getNotifyEmails($e, $eUser) as $email) {

								\main\MailLib::getInstance()
									->setStructure($e['structure'])
									->setTo($email)
									->setContent(...$content)
									->send();

							}

						}
						break;

				}

				if($e['email'] !== NULL) {

					$e['status'] = Invite::INVALID;
					self::update($e, ['status']);
				}

			} else {
				Invite::model()->rollBack();
				return FALSE;
			}

		}

		Invite::model()->commit();

		return ($affected > 0);

	}

	/**
	 * L'AMAP reste dehors : elle clôt l'invitation de la fiche depuis ses propres gestes
	 * (`amap\MembershipRequestLib::enter()`).
	 */
	private static function isCustomerLinkedElsewhere(Invite $e, \user\User $eUser): bool {

		if(
			$e['type'] !== Invite::CUSTOMER or
			$e['structure']->isAmap()
		) {
			return FALSE;
		}

		$eCustomerLinked = \selling\CustomerLib::getByUserAndStructure($eUser, $e['structure']);

		return (
			$eCustomerLinked->notEmpty() and
			$eCustomerLinked->is(\selling\CustomerInviteLib::getCustomerByInvite($e)) === FALSE
		);

	}

	private static function acceptCustomer(Invite $e, \user\User $eUser): void {

		$eCustomer = \selling\CustomerInviteLib::getCustomerByInvite($e);

		// La fiche garde son adresse : la structure a pu la changer depuis l'envoi de l'invitation
		\selling\CustomerLib::associateUser($eCustomer, new \user\User(['id' => $eUser['id'], 'email' => $eCustomer['email']]));

	}

	/**
	 * `$rights` porte ce que la ferme a choisi sur l'écran d'entrée. `NULL` n'est pas un choix :
	 * `getSharesForCouple()` écrit alors ce que cet écran allume d'avance.
	 */
	protected static function acceptMember(Invite $e, \user\User $eUser, Structure $eStructureProducer = new Structure(), ?array $rights = NULL): void {

		// Une seconde structure ne vaut pas une seconde adhésion : le rattachement s'écrit seul.
		if(
			$e->isAmapProducer() and
			MemberLib::isMember($eUser, $e['structure'])
		) {

			$e['memberCreated'] = FALSE;

			\amap\ProducerLib::create($e['eProducer']);
			return;

		}

		// Une personne de l'équipe à qui l'on avait retiré tout rôle a gardé son adhésion
		// (`MemberLib::deleteInternal()`) : l'invitation la fait entrer de nouveau, au lieu d'en insérer une
		// seconde que `UNIQUE (user, structure)` refuserait. Elle vaut une adhésion créée, et ce qui suit
		// s'applique à elle comme à une nouvelle.
		$eMember = MemberLib::getRevokedForUpdate($e['structure'], $eUser);

		if($eMember->notEmpty()) {

			$eMember['role'] = $e['memberRole'];
			$eMember['status'] = Member::IN;
			$eMember['inviteKey'] = $e['key'];

			MemberLib::update($eMember, ['role', 'status', 'inviteKey']);

		} else {

			$eMember = new Member([
				'user' => $eUser,
				'structure' => $e['structure'],
				'role' => $e['memberRole'],
				'status' => Member::IN,
				'inviteKey' => $e['key']
			]);

			MemberLib::create($eMember);

			// ⚠️ **Rien ne suit une adhésion qui n'a pas eu lieu.** Sur un double envoi, l'insertion
			// lève `DuplicateException` et `MemberLib::create()` répond par un `rollBack()` — qui remet
			// la pile de transactions à zéro (`Module.php:1910`) et défait donc **celle que `accept()`
			// vient d'ouvrir**. Sans ce retour, tout ce qui suit s'exécuterait en autocommit, hors de
			// la transaction que le `rollBack()` final ne peut plus reprendre : le rattachement de la
			// ferme et le rangement en sous-groupe s'écriraient au nom de quelqu'un qui n'est pas
			// entré, et resteraient.
			if($eMember->exists() === FALSE) {
				return;
			}

		}

		$e['memberCreated'] = TRUE;

		// La personne sans compte que l'invitation désigne devient ce compte : son passé le suit, et elle
		// quitte l'équipe. Un refus passe par `Member::fail()`, que le `$fw` d'`accept()` voit et défait.
		if(
			$e['member']->notEmpty() and
			MemberLib::transferGhost(new Member([
				'id' => $e['member']['id'],
				'structure' => $e['structure']
			]), $eUser) === FALSE
		) {
			return;
		}

		\user\TosLib::acceptOnStructure($eUser);

		NotificationLib::memberJoined($eMember);

		// Le sous-groupe se pose à l'invitation et s'applique ici, une personne étant ce qu'un
		// sous-groupe range. Il peut avoir été clos entre-temps : l'invitation reste valable, et
		// clore n'a jamais retiré personne.
		if($e['memberSection']->notEmpty()) {
			SectionLib::associateUser($e['memberSection'], $eUser);
		}

		if($eStructureProducer->notEmpty()) {

			if($e->isAmapProducer()) {
				\amap\ProducerLib::create($e['eProducer']);
				return;
			}

			AffiliationLib::create(new Affiliation([
				'user' => $eUser,
				'structureProducer' => $eStructureProducer,
				'structureCommunity' => $e['structure'],
			]), $rights);

		}

	}

	/**
	 * L'invitation qui peut encore rattacher la personne sans compte. Une invitation expirée reste en
	 * attente jusqu'à son nettoyage (`clean()`), mais ne s'accepte plus : elle n'empêche pas d'en
	 * envoyer une autre.
	 */
	public static function getPendingByMember(Member $eMember): Invite {

		return Invite::model()
			->select(Invite::getSelection())
			->whereStructure($eMember['structure'])
			->whereMember($eMember)
			->whereStatus(Invite::PENDING)
			->or(
				fn() => $this->whereExpiresAt(NULL),
				fn() => $this->whereExpiresAt('>=', \Clock::date())
			)
			->get();

	}

	/**
	 * Les invitations qui désignent une personne sans compte ne servent plus quand elle disparait :
	 * acceptées, elles ne rattacheraient plus rien.
	 */
	public static function invalidateByMember(Member $eMember): void {

		// Écriture de masse : une seule invitation attend en principe, mais toutes changent d'état.
		Invite::model()
			->whereMember($eMember)
			->whereStatus(Invite::PENDING)
			->update([
				'status' => Invite::INVALID
			]);

	}

	public static function deleteByRole(Role $eRole): void {

		$eRole->expects(['id', 'structure']);

		Invite::model()
			->whereStructure($eRole['structure'])
			->whereMemberRole($eRole)
			->delete();

	}

	public static function delete(Invite $e): void {

		Invite::model()->beginTransaction();

			if(StructureSetting::hasCommercialisationApp()) {
				\selling\CustomerInviteLib::deleteByInvite($e);
				\shop\ShopInviteLib::deleteByInvite($e);
			}

			parent::delete($e);

		Invite::model()->commit();

	}

	public static function clean() {

		Invite::model()
			->whereExpiresAt('<', new \Sql('NOW() - INTERVAL 7 DAY'))
			->update([
				'status' => Invite::INVALID
			]);

		Invite::model()
			->where(Invite::model()->field('used').' = '.Invite::model()->field('limit'))
			->whereLastUsedAt('<', new \Sql('NOW() - INTERVAL 7 DAY'))
			->update([
				'status' => Invite::INVALID
			]);

	}

}
?>
