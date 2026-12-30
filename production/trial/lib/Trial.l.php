<?php
namespace trial;

/**
 * Les essais variétaux d'un groupe : une espèce, des variétés, des critères, puis des participants
 * qui notent. Tout vit dans la base commune, l'essai appartenant au groupe et non à une ferme.
 *
 * Un refus sous verrou rend la main par commit() et non par rollBack() : rien n'est encore écrit,
 * et rollBack() vide toute la pile des transactions (`ModuleModel::rollBack()`), celle de l'appelant
 * comprise.
 */
class TrialLib extends TrialCrud {

	// La création passe en deux étapes (décidé le 2026-12-16) : l'essai et sa description publique, puis
	// l'invitation (`getPropertiesUpdate('invitation')`). Qui crée l'essai en est le créateur, la case et la
	// description lui reviennent.
	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['plant', 'season', 'name', 'presentation', 'public'];
	}

	// L'espèce ne se propose que tant qu'elle peut changer : posté une fois la première variété
	// ajoutée, le champ échouerait dans build() sur une valeur que le panneau n'affiche plus.
	// `reminder` se construit d'abord, puis `deadline`, puis `reminderDays`, chacun lisant les précédents
	// (`Trial::properties()`). La description publique, la case et les financeurs ne s'ouvrent qu'au
	// créateur (`Trial::canWritePresentation()`) ; l'étape d'invitation de la création ne porte que le
	// message, le calendrier et les financeurs.
	public static function getPropertiesUpdate(?string $origin = NULL): \Closure {

		return function(Trial $e) use($origin): array {

			$presentation = $e->canWritePresentation();

			if($origin === 'invitation') {
				return array_merge(['description', 'reminder', 'deadline', 'reminderDays'], $presentation ? ['funders'] : []);
			}

			$properties = array_merge(
				['season', 'name'],
				$presentation ? ['presentation', 'public'] : [],
				['description', 'reminder', 'deadline', 'reminderDays', 'anonymous'],
				$presentation ? ['funders'] : []
			);

			if($e->acceptUpdatePlant()) {
				array_unshift($properties, 'plant');
			}

			return $properties;

		};

	}

	// L'objet et le message d'une relance de l'équipe, qui ne s'écrivent nulle part (`Trial::properties()`).
	public static function getPropertiesRemind(): array {
		return ['reminderSubject', 'reminderMessage'];
	}

	/** Le réseau a-t-il un essai à montrer à ses membres, qui n'en lisent pas les brouillons ? */
	public static function hasByCommunity(\structure\Structure $eStructure): bool {

		return Trial::model()
			->whereCommunity($eStructure)
			->whereStatus('!=', Trial::DRAFT)
			->exists();

	}

	/**
	 * Les essais du groupe, sans ceux en préparation pour qui n'est pas de l'équipe (`Trial::assertRead()`).
	 */
	public static function getByCommunity(\structure\Structure $eStructure, bool $withDraft): \Collection {

		return Trial::model()
			->select(Trial::getSelection())
			->whereCommunity($eStructure)
			->whereStatus('!=', Trial::DRAFT, if: $withDraft === FALSE)
			->sort(['season' => SORT_DESC, 'name' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Les essais en cours du groupe pour la tuile de son tableau de bord, la date limite la plus proche d'abord et ceux
	 * sans date limite ensuite.
	 */
	public static function getOpenByCommunity(\structure\Structure $eStructure): \Collection {

		return Trial::model()
			->select(['id', 'community', 'name'] + Trial::getSelectionProgress())
			->whereCommunity($eStructure)
			->whereStatus(Trial::OPEN)
			->sort(new \Sql('deadline IS NULL, deadline, name, id'))
			->getCollection(index: 'id');

	}

	/**
	 * Les essais que la page publique du groupe liste, les derniers publiés d'abord : ceux dont la page
	 * publique s'ouvre (`Trial::acceptPublicRead()`).
	 */
	public static function getPublicByCommunity(\structure\Structure $eStructure): \Collection {

		if($eStructure->acceptCommunityFeature('hasCommunityTrial') === FALSE) {
			return new \Collection();
		}

		return Trial::model()
			->select(Trial::getSelection())
			->whereCommunity($eStructure)
			->wherePublic(TRUE)
			->wherePublishedAt('!=', NULL)
			->sort(['publishedAt' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(index: 'id');

	}

	/**
	 * L'essai relu sous verrou, avec ses deux nombres : toute écriture qui ajoute une variété ou un
	 * critère, ou qui change l'espèce, passe par lui, et deux écritures sur le même essai attendent
	 * l'une après l'autre au lieu de compter chacune sous le plafond.
	 */
	public static function getForUpdate(Trial $eTrial): Trial {

		$eTrial->expects(['id']);

		return Trial::model()
			->select(Trial::getSelection())
			->whereId($eTrial)
			->option('for-update')
			->get();

	}

	/**
	 * Un essai naît avec sa note globale et les critères communs de son espèce, ceux que les fermes
	 * suivent le plus (`reference\Plant.criteria`).
	 */
	public static function create(Trial $e): void {

		$e->expects(['community', 'plant']);

		Trial::model()->beginTransaction();

		parent::create($e);

		CriterionLib::createOverall($e);
		CriterionLib::createCommon(self::getForUpdate($e));

		Trial::model()->commit();

	}

	/**
	 * Une autre espèce apporte ses propres critères communs : ceux de l'ancienne se retirent, et ceux
	 * de la nouvelle prennent les places libres sous le plafond, les plus suivis d'abord.
	 *
	 * Les financeurs construits (`funders`, qui n'est pas une colonne) s'écrivent sous le même verrou. Cocher
	 * la case d'un essai déjà clôturé le publie aussitôt, comme sa clôture l'aurait fait.
	 */
	public static function update(Trial $e, array $properties): void {

		Trial::model()->beginTransaction();

		$eTrialLocked = self::getForUpdate($e);

		// Relue sous verrou : une variété ajoutée depuis l'ouverture du panneau ferme l'espèce.
		if(
			in_array('plant', $properties, TRUE) and
			$eTrialLocked->acceptUpdatePlant() === FALSE
		) {

			Trial::model()->commit();
			Trial::fail('plant.varieties');
			return;

		}

		// Relus sous le verrou que prend aussi l'ajout d'un financeur : un nom pris depuis l'ouverture du panneau compte.
		if(
			in_array('funders', $properties, TRUE) and
			$e->offsetExists('funders') and
			FunderLib::acceptNames($e, $e['funders']) === FALSE
		) {

			Trial::model()->commit();
			Trial::fail('funders.duplicate');
			return;

		}

		$columns = array_values(array_diff($properties, ['funders']));

		if(
			in_array('public', $columns, TRUE) and
			$e['public'] and
			$eTrialLocked->isClosed() and
			$eTrialLocked['publishedAt'] === NULL
		) {
			$e['publishedAt'] = \Clock::datetime();
			$columns[] = 'publishedAt';
		}

		// Les financeurs seuls n'écrivent aucune colonne de l'essai.
		if($columns !== []) {
			parent::update($e, $columns);
		}

		if(
			in_array('funders', $properties, TRUE) and
			$e->offsetExists('funders')
		) {
			FunderLib::saveForTrial($e, $e['funders']);
		}

		if(
			in_array('plant', $properties, TRUE) and
			$eTrialLocked['plant']->is($e['plant']) === FALSE
		) {

			CriterionLib::deleteCommon($eTrialLocked);
			CriterionLib::createCommon(self::getForUpdate($e));

		}

		Trial::model()->commit();

	}

	/**
	 * Lance l'essai : les invitations partent par la tâche `trial/cron/invite`. Les conditions se
	 * relisent sous verrou, une variété ou un participant retirés depuis l'ouverture de la page
	 * fermant le démarrage.
	 */
	public static function start(Trial $e): void {

		Trial::model()->beginTransaction();

		$eTrialLocked = self::getForUpdate($e);

		if($eTrialLocked->isDraft() === FALSE) {

			Trial::model()->commit();
			Trial::fail('start.status');
			return;

		}

		if($eTrialLocked['participants'] === 0) {

			Trial::model()->commit();
			Trial::fail('start.participants');
			return;

		}

		if($eTrialLocked->acceptStart() === FALSE) {

			Trial::model()->commit();
			Trial::fail('start.check');
			return;

		}

		$e['status'] = Trial::OPEN;

		parent::update($e, ['status']);

		Trial::model()->commit();

	}

	/**
	 * Clôturer ferme la saisie des participants, et rouvrir la leur rend. Rouvrir n'efface pas `publishedAt` :
	 * un essai publié reste public (décidé le 2026-12-16). Aucun e-mail ne part :
	 * les participants lisent les moyennes sur la page de l'essai. L'état se relit
	 * sous verrou, deux gestes de l'équipe sur le même essai passant l'un après l'autre.
	 */
	public static function close(Trial $e): void {

		Trial::model()->beginTransaction();

		$eTrialLocked = self::getForUpdate($e);

		if($eTrialLocked->acceptClose() === FALSE) {

			Trial::model()->commit();
			Trial::fail('close.check');
			return;

		}

		$e['status'] = Trial::CLOSED;
		$e['closedAt'] = \Clock::datetime();

		$properties = ['status', 'closedAt'];

		// La première clôture d'un essai coché le publie ; une clôture après réouverture garde la date.
		if($eTrialLocked->acceptPublish()) {
			$e['publishedAt'] = $e['closedAt'];
			$properties[] = 'publishedAt';
		}

		parent::update($e, $properties);

		Trial::model()->commit();

	}

	public static function reopen(Trial $e): void {

		Trial::model()->beginTransaction();

		if(self::getForUpdate($e)->acceptReopen() === FALSE) {

			Trial::model()->commit();
			Trial::fail('reopen.check');
			return;

		}

		$e['status'] = Trial::OPEN;
		$e['closedAt'] = NULL;

		parent::update($e, ['status', 'closedAt']);

		Trial::model()->commit();

	}

	/**
	 * La relance de l'équipe, aux participants cochés dans le panneau. `$e` porte l'objet et le
	 * message construits, qui ne valent que pour cet envoi. Chacun se réserve puis reçoit son e-mail,
	 * sans transaction autour : un e-mail parti ne se reprend pas, et sa réservation doit rester.
	 *
	 * Rend le nombre d'e-mails partis.
	 */
	public static function remind(Trial $e, \Collection $cParticipant): int {

		$sent = 0;

		foreach($cParticipant as $eParticipant) {

			if(ParticipantLib::remind($eParticipant, $e)) {
				$sent++;
			}

		}

		return $sent;

	}

	/**
	 * Les essais dont la relance automatique part aujourd'hui, le nombre de jours choisi pour l'essai
	 * avant la date limite (`reminderDays`). Une date limite déjà plus proche que ce nombre de jours
	 * n'a pas de relance automatique : le jour est passé. La table `trial` se lit entière, comme pour
	 * les invitations (`ParticipantLib::getToInvite()`).
	 */
	public static function getToRemind(): \Collection {

		return Trial::model()
			->select(Trial::getSelection())
			->whereStatus(Trial::OPEN)
			->whereReminder(TRUE)
			->where(new \Sql('DATEDIFF(m1.deadline, '.Trial::model()->format(\Clock::date()).') = m1.reminderDays'))
			->getCollection();

	}

	/**
	 * La relance automatique, du texte de Ouvretaferme. Une relance de l'équipe partie le même jour
	 * en tient lieu : la réservation de `ParticipantLib::remind()` n'envoie qu'une fois par jour.
	 */
	public static function remindAll(): void {

		foreach(self::getToRemind() as $eTrial) {

			if($eTrial->acceptRemind() === FALSE) {
				continue;
			}

			// Le jour de la relance ne revient pas : une erreur sur un participant n'en prive pas les suivants.
			foreach(ParticipantLib::getToRemind($eTrial) as $eParticipant) {

				try {
					ParticipantLib::remind($eParticipant);
				} catch(\Throwable $exception) {
					\dev\ErrorPhpLib::handleException($exception);
				}

			}

		}

	}

	/**
	 * Seul un essai en préparation se supprime. L'état se relit sous verrou : démarré par un collègue depuis
	 * l'ouverture de la page, il partirait avec les participants qu'il vient d'inviter.
	 */
	public static function delete(Trial $e): void {

		$e->expects(['id']);

		Trial::model()->beginTransaction();

		$eTrialLocked = self::getForUpdate($e);

		if(
			$eTrialLocked->notEmpty() and
			$eTrialLocked->isDraft() === FALSE
		) {

			Trial::model()->commit();
			Trial::fail('delete.started');
			return;

		}

		ParticipantLib::deleteByTrial($e);
		FunderLib::deleteByTrial($e);
		CriterionLib::deleteByTrial($e);
		VarietyLib::deleteByTrial($e);

		parent::delete($e);

		Trial::model()->commit();

	}

}
?>
