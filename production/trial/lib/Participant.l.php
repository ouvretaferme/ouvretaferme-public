<?php
namespace trial;

/**
 * Les participants d'un essai : des membres du groupe que l'équipe invite. L'invitation part par
 * la tâche `trial/cron/invite` une fois l'essai démarré, jamais au moment où l'équipe coche.
 *
 * Un refus sous verrou rend la main par commit() et non par rollBack() : rien n'est encore écrit,
 * et rollBack() vide toute la pile des transactions (`ModuleModel::rollBack()`), celle de l'appelant
 * comprise.
 */
class ParticipantLib extends ParticipantCrud {

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['anonymous'];
	}

	/**
	 * Les membres du groupe, indexés par compte : seuls eux peuvent être invités. Un compte qui a
	 * rattaché sa ferme au groupe en est membre par construction (`AffiliationLib::getByCommunity()`).
	 * Un compte que l'invitation ne pourrait pas joindre n'est pas proposé (`ParticipantLib::isReachable()`).
	 */
	public static function getCandidates(Trial $eTrial): \Collection {

		$eTrial->expects(['community']);

		$cUser = new \Collection();

		foreach(\structure\MemberLib::getByStructure($eTrial['community'], index: NULL) as $eMember) {

			if(self::isReachable($eMember['user'])) {
				$cUser[$eMember['user']['id']] = $eMember['user'];
			}

		}

		return $cUser;

	}

	/**
	 * Un compte fermé ou suspendu peut rester membre du groupe, et un compte peut n'avoir aucune
	 * adresse (`user.yml`, `?email`) : ni l'un ni l'autre ne reçoit l'invitation.
	 */
	public static function isReachable(\user\User $eUser): bool {

		$eUser->expects(['email', 'status']);

		return (
			$eUser['email'] !== NULL and
			$eUser['status'] === \user\User::ACTIVE
		);

	}

	/**
	 * Les participants dans l'ordre de leur numéro, chacun avec le nombre de variétés où il a déjà
	 * saisi une valeur ou posé une photo, comme les compte `prepareEntry()`, ou déclaré la variété non
	 * cultivée. Une variété qui porte une valeur et une photo ne compte qu'une fois : ses photos ne
	 * comptent que sans valeur. Les comptes s'additionnent sans se recouvrir : la déclaration efface
	 * les valeurs et les photos de la variété, et ni l'une ni l'autre ne s'écrit plus sur une variété
	 * déclarée, sous le verrou du participant (`ValueLib::saveForVariety()`, `PhotoLib::create()`).
	 *
	 * Ceux qui ne participent pas ferment la liste : les autres, que l'onglet compte, se lisent d'un bloc.
	 */
	public static function getByTrial(Trial $eTrial): \Collection {

		return Participant::model()
			->select(self::getSelectionProgress())
			->whereTrial($eTrial)
			->sort(new \Sql('m1.declinedAt IS NOT NULL, m1.number'))
			->getCollection(index: 'id');

	}

	/**
	 * Les participants dont l'essai attend ou a reçu une saisie, dans l'ordre de leur numéro : une ferme qui ne participe
	 * pas n'entre dans aucun résultat, ni ce que l'équipe avait saisi pour elle.
	 */
	public static function getParticipating(Trial $eTrial): \Collection {

		return Participant::model()
			->select(self::getSelectionProgress())
			->whereTrial($eTrial)
			->whereDeclinedAt(NULL)
			->sort(['number' => SORT_ASC])
			->getCollection(index: 'id');

	}

	private static function getSelectionProgress(): array {

		return Participant::getSelection() + [
			'varietiesFilled' => new \Sql(
				new ValueModel()
					->select(['count' => new \Sql('COUNT(DISTINCT variety)')])
					->where('s1.participant', new \Sql('m1.id'))
					->getSql().' + '.
				new PhotoModel()
					->select(['count' => new \Sql('COUNT(DISTINCT variety)')])
					->where('s1.participant', new \Sql('m1.id'))
					->where('NOT '.new ValueModel()
						->where('t1.participant', new \Sql('s1.participant'))
						->where('t1.variety', new \Sql('s1.variety'))
						->existsSql('t'))
					->getSql().' + '.
				new ParticipantVarietyModel()
					->select(['count' => new \Sql('COUNT(*)')])
					->where('s1.participant', new \Sql('m1.id'))
					->whereNotGrown(TRUE)
					->getSql(),
				'int'
			),
		];

	}

	/**
	 * Les participants qu'une relance vise : ceux qui n'ont ni terminé ni refusé, dans l'ordre de leur
	 * numéro, avec leur avancement, que l'e-mail rappelle.
	 */
	public static function getToRemind(Trial $eTrial): \Collection {

		return Participant::model()
			->select(self::getSelectionProgress())
			->whereTrial($eTrial)
			->whereFinishedAt(NULL)
			->whereDeclinedAt(NULL)
			->sort(['number' => SORT_ASC])
			->getCollection(index: 'id');

	}

	public static function getByTrialAndUser(Trial $eTrial, \user\User $eUser): Participant {

		return Participant::model()
			->select(Participant::getSelection())
			->whereTrial($eTrial)
			->whereUser($eUser)
			->get();

	}

	/**
	 * La participation d'un compte à chacun de ces essais, indexée par essai, avec l'avancement que la liste affiche.
	 */
	public static function getByTrialsAndUser(\Collection $cTrial, \user\User $eUser): \Collection {

		if($cTrial->empty()) {
			return new \Collection();
		}

		return Participant::model()
			->select(self::getSelectionProgress())
			->whereTrial('IN', $cTrial->getIds())
			->whereUser($eUser)
			->getCollection(index: 'trial');

	}

	/**
	 * Ce qu'un compte a encore à saisir dans les essais du réseau (`Participant::isEntryPending()`), le plus ancien essai
	 * d'abord : ses invitations dont l'essai est en cours et qu'il n'a pas terminées.
	 */
	public static function getPendingByCommunity(\structure\Structure $eStructure, \user\User $eUser): \Collection {

		$cTrial = Trial::model()
			->select('id')
			->whereCommunity($eStructure)
			->whereStatus(Trial::OPEN)
			->getCollection();

		if($cTrial->empty()) {
			return new \Collection();
		}

		return Participant::model()
			->select(Participant::getSelection())
			->whereTrial('IN', $cTrial)
			->whereUser($eUser)
			->sort(['trial' => SORT_ASC])
			->getCollection()
			->find(fn(Participant $eParticipant) => $eParticipant->isEntryPending());

	}

	public static function countUnfinished(Trial $eTrial): int {

		return Participant::model()
			->whereTrial($eTrial)
			->whereFinishedAt(NULL)
			->whereDeclinedAt(NULL)
			->count();

	}

	/**
	 * Le participant puis l'essai, relus sous verrou dans la transaction de l'écriture qui s'y fie. L'essai porte le verrou
	 * que sa clôture prend (`TrialLib::close()`) : une saisie validée pendant la clôture ne s'écrit pas après elle, et la
	 * règle reste celle de la page (`Participant::acceptSave()`). Vide quand l'équipe a retiré le participant.
	 */
	public static function getForUpdate(Participant $eParticipant): Participant {

		$eParticipantLocked = Participant::model()
			->select(Participant::getSelection())
			->whereId($eParticipant)
			->option('for-update')
			->get();

		if($eParticipantLocked->notEmpty()) {
			$eParticipantLocked['trial'] = TrialLib::getForUpdate($eParticipantLocked['trial']);
		}

		return $eParticipantLocked;

	}

	/**
	 * Ce que la saisie affiche : les variétés et les critères de l'essai, et sur chaque variété ses
	 * cases (`cValue`, par critère), ses photos (`ccPhoto`, par critère), `notGrown`, le nombre de
	 * critères remplis (`filled`) et le nombre de cases que « non cultivée » effacerait (`erased`).
	 * Un critère photo est rempli par ses photos. Le participant reçoit `varietiesEmpty`.
	 *
	 * @return array{0: \Collection, 1: \Collection}
	 */
	public static function prepareEntry(Participant $eParticipant): array {

		$eTrial = $eParticipant['trial'];

		$cVariety = VarietyLib::getByTrial($eTrial);
		$cCriterion = CriterionLib::getByTrial($eTrial);

		$ccValue = ValueLib::getByParticipant($eParticipant);
		$cccPhoto = PhotoLib::getByParticipant($eParticipant);
		$cParticipantVariety = ParticipantVarietyLib::getByParticipant($eParticipant);

		$eParticipant['varietiesEmpty'] = 0;

		foreach($cVariety as $varietyId => $eVariety) {

			$cValue = $ccValue->offsetExists($varietyId) ? $ccValue[$varietyId] : new \Collection();
			$ccPhoto = $cccPhoto->offsetExists($varietyId) ? $cccPhoto[$varietyId] : new \Collection();

			$filled = 0;
			$erased = $cValue->count();

			foreach($cCriterion as $criterionId => $eCriterion) {

				if(
					$cValue->offsetExists($criterionId) or
					$ccPhoto->offsetExists($criterionId)
				) {
					$filled++;
				}

				if($ccPhoto->offsetExists($criterionId)) {
					$erased += $ccPhoto[$criterionId]->count();
				}

			}

			$eVariety['cValue'] = $cValue;
			$eVariety['ccPhoto'] = $ccPhoto;
			$eVariety['notGrown'] = $cParticipantVariety->offsetExists($varietyId);
			$eVariety['filled'] = $filled;
			$eVariety['erased'] = $erased;

			if(
				$filled === 0 and
				$eVariety['notGrown'] === FALSE
			) {
				$eParticipant['varietiesEmpty']++;
			}

		}

		return [$cVariety, $cCriterion];

	}

	/**
	 * Invite les comptes cochés dans le panneau. Chacun doit être membre du groupe, relu ici : le
	 * formulaire ne propose que des membres, mais un POST peut nommer n'importe quel compte.
	 *
	 * Le numéro vient du compteur de l'essai relu sous verrou, et ne se réattribue jamais : un
	 * participant retiré laisse son numéro vacant, pour que « Participant 3 » désigne toujours la
	 * même personne dans les résultats.
	 *
	 * Les participants déjà inscrits se relisent sous le verrou de l'essai, avant toute écriture :
	 * toute invitation passe par ce verrou, donc la liste relue ne peut plus changer, et un refus
	 * n'a rien écrit ni consommé du compteur.
	 */
	public static function createCollection(Trial $eTrial, array $userIds): void {

		$cUserCandidate = self::getCandidates($eTrial);

		$userIds = array_unique(array_map(intval(...), $userIds));

		if($userIds === []) {
			Participant::fail('user.empty');
			return;
		}

		foreach($userIds as $userId) {

			if($cUserCandidate->offsetExists($userId) === FALSE) {
				Participant::fail('user.candidate', [$eTrial]);
				return;
			}

		}

		Participant::model()->beginTransaction();

		$eTrialLocked = TrialLib::getForUpdate($eTrial);

		if($eTrialLocked->acceptInvite() === FALSE) {

			Participant::model()->commit();
			Participant::fail('trial.closed');
			return;

		}

		$usersExisting = Participant::model()
			->whereTrial($eTrialLocked)
			->whereUser('IN', $userIds)
			->count();

		if($usersExisting > 0) {

			Participant::model()->commit();
			Participant::fail('user.duplicate');
			return;

		}

		foreach($userIds as $userId) {

			$eTrialLocked['participantNumber']++;

			// Rien n'est posté ici que build() vérifierait : le compte est relu contre les membres du
			// groupe, le numéro vient du compteur, les dates partent vides.
			$eParticipant = new Participant([
				'trial' => $eTrialLocked,
				'user' => $cUserCandidate[$userId],
				'number' => $eTrialLocked['participantNumber'],
				'anonymous' => FALSE,
				'invitedAt' => NULL,
				'declinedAt' => NULL,
				'startedAt' => NULL,
				'finishedAt' => NULL,
			]);

			parent::create($eParticipant);

		}

		TrialLib::update($eTrialLocked, ['participantNumber']);

		Participant::model()->commit();

	}

	/**
	 * Commencer, refuser et terminer relisent la ligne et l'essai sous verrou : deux gestes du même compte passent l'un
	 * après l'autre, et aucun ne s'écrit après la clôture de l'essai.
	 */
	public static function start(Participant $e): void {

		Participant::model()->beginTransaction();

		$eParticipantLocked = self::getForUpdate($e);

		if(
			$eParticipantLocked->empty() or
			$eParticipantLocked->acceptStart() === FALSE
		) {

			Participant::model()->commit();
			Participant::fail('start.changed');
			return;

		}

		$e['startedAt'] = \Clock::datetime();
		$e['declinedAt'] = NULL;

		self::update($e, ['startedAt', 'declinedAt']);

		Participant::model()->commit();

	}

	public static function decline(Participant $e): void {

		Participant::model()->beginTransaction();

		$eParticipantLocked = self::getForUpdate($e);

		if(
			$eParticipantLocked->empty() or
			$eParticipantLocked->acceptDecline() === FALSE
		) {

			Participant::model()->commit();
			Participant::fail('decline.changed');
			return;

		}

		$e['declinedAt'] = \Clock::datetime();

		self::update($e, ['declinedAt']);

		Participant::model()->commit();

	}

	public static function finish(Participant $e): void {

		Participant::model()->beginTransaction();

		$eParticipantLocked = self::getForUpdate($e);

		if(
			$eParticipantLocked->empty() or
			$eParticipantLocked->acceptFinish() === FALSE
		) {

			Participant::model()->commit();
			Participant::fail('finish.changed');
			return;

		}

		$e['finishedAt'] = \Clock::datetime();

		self::update($e, ['finishedAt']);

		Participant::model()->commit();

	}

	/**
	 * Quitter l'essai ou en être retiré efface tout ce que le participant y a saisi. Les fichiers des
	 * photos quittent le stockage après le COMMIT (`MediaLib::deleteFiles()`).
	 */
	public static function delete(Participant $e): void {

		$e->expects(['id']);

		Participant::model()->beginTransaction();

		PhotoLib::deleteByParticipant($e);
		ValueLib::deleteByParticipant($e);
		ParticipantVarietyLib::deleteByParticipant($e);

		parent::delete($e);

		Participant::model()->commit();

		\media\MediaLib::deleteFiles();

	}

	/**
	 * Un essai supprimé emporte tous ses participants, en masse comme FunderLib::deleteByTrial() : seules les photos
	 * gardent leur boucle, chacune ayant son fichier à retirer du stockage (`PhotoFileLib::deleteByHash()`).
	 */
	public static function deleteByTrial(Trial $eTrial): void {

		$cParticipant = Participant::model()
			->select('id')
			->whereTrial($eTrial)
			->getCollection();

		if($cParticipant->empty()) {
			return;
		}

		PhotoLib::deleteByParticipants($cParticipant);
		ValueLib::deleteByParticipants($cParticipant);
		ParticipantVarietyLib::deleteByParticipants($cParticipant);

		Participant::model()
			->whereTrial($eTrial)
			->delete();

	}

	/**
	 * Les participants des essais en cours dont l'invitation n'est pas partie, sauf ceux qui ont refusé
	 * sans l'attendre. La table `trial` se lit entière : quelques dizaines d'essais par an, et aucun
	 * index ne gagne rien sur trois statuts.
	 */
	public static function getToInvite(): \Collection {

		$trials = Trial::model()
			->whereStatus(Trial::OPEN)
			->getColumn('id');

		if($trials === []) {
			return new \Collection();
		}

		// L'auteur de l'essai signe l'invitation : il se lit avec la ligne, et non une fois par participant.
		$select = Participant::getSelection();
		$select['trial']['createdBy'] = ['firstName', 'lastName'];

		return Participant::model()
			->select($select)
			->whereTrial('IN', $trials)
			->whereInvitedAt(NULL)
			->whereDeclinedAt(NULL)
			->getCollection();

	}

	/**
	 * La ligne se réserve avant l'envoi : deux passes qui se chevauchent ne réservent pas la même, et
	 * aucune n'envoie deux fois ni à qui vient de refuser. Un envoi qui échoue après la réservation ne
	 * repart pas seul : la relance de l'équipe le rattrape.
	 *
	 * Un compte injoignable (`isReachable()`) ne se réserve pas : sa ligne reste à inviter, et la passe
	 * continue avec les suivants. Il repart le jour où le compte retrouve une adresse ou rouvre.
	 *
	 * Rend TRUE si l'invitation est partie par cet appel. L'essai porte le nom de son auteur, que
	 * `getToInvite()` charge avec la ligne.
	 */
	public static function invite(Participant $e): bool {

		$e->expects(['trial', 'user']);

		if(
			$e['trial']->acceptWrite() === FALSE or
			self::isReachable($e['user']) === FALSE
		) {
			return FALSE;
		}

		$e['invitedAt'] = \Clock::datetime();

		$affected = Participant::model()
			->select('invitedAt')
			->whereInvitedAt(NULL)
			->whereDeclinedAt(NULL)
			->update($e);

		if($affected === 0) {
			return FALSE;
		}

		\main\MailLib::getInstance()
			->setTo($e['user']['email'])
			->setContent(...new MailUi()->getInvitation($e, $e['trial']['createdBy']))
			->send();

		return TRUE;

	}

	public static function isRemindedToday(Participant $e): bool {

		$e->expects(['remindedAt']);

		return (
			$e['remindedAt'] !== NULL and
			substr($e['remindedAt'], 0, 10) === \Clock::date()
		);

	}

	/**
	 * Une relance, de l'équipe ou de la tâche, au plus une par jour et par participant. L'essai se
	 * relit juste avant la réservation : la tâche lit ses essais au départ, et l'un d'eux peut être
	 * clôturé pendant qu'elle envoie. La réservation ne prend qu'un participant qui n'a ni terminé ni refusé
	 * et qui n'a pas été relancé aujourd'hui : elle se juge sur la dernière version de la ligne, donc
	 * l'équipe et la tâche qui relancent le même matin n'envoient qu'un e-mail.
	 *
	 * `$eTrialSent` porte l'objet et le message que l'équipe a écrits ; vide, l'e-mail prend le texte
	 * de Ouvretaferme.
	 *
	 * Rend TRUE si la relance est partie par cet appel.
	 */
	public static function remind(Participant $e, Trial $eTrialSent = new Trial()): bool {

		$e->expects(['trial', 'user', 'varietiesFilled']);

		$eTrial = TrialLib::getById($e['trial']);

		if(
			$eTrial->acceptRemind() === FALSE or
			self::isReachable($e['user']) === FALSE
		) {
			return FALSE;
		}

		$today = \Clock::date();

		$e['remindedAt'] = \Clock::datetime();

		$affected = Participant::model()
			->select('remindedAt')
			->whereFinishedAt(NULL)
			->whereDeclinedAt(NULL)
			->or(
				fn() => $this->whereRemindedAt(NULL),
				fn() => $this->whereRemindedAt('<', $today)
			)
			->update($e);

		if($affected === 0) {
			return FALSE;
		}

		\main\MailLib::getInstance()
			->setTo($e['user']['email'])
			->setContent(...new MailUi()->getReminder($e, $eTrial, $eTrialSent))
			->send();

		return TRUE;

	}

	public static function inviteAll(): void {

		foreach(self::getToInvite() as $eParticipant) {
			self::invite($eParticipant);
		}

	}

}
?>
