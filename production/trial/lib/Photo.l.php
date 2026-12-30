<?php
namespace trial;

/**
 * Les photos d'une case, au plus `Photo::MAX`. Le fichier d'une photo retirée quitte le stockage
 * après le COMMIT : une photo retirée ne se lit plus, même par qui en garde l'adresse.
 *
 * Un refus sous verrou rend la main par commit() et non par rollBack() : rien n'est encore écrit,
 * et rollBack() vide toute la pile des transactions (`ModuleModel::rollBack()`), celle de l'appelant
 * comprise.
 */
class PhotoLib extends PhotoCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['hash', 'caption', 'takenAt'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['caption', 'takenAt'];
	}

	// Le média d'une photo, pour la route qui en sert le fichier : un média effacé ne se sert plus.
	public static function getMedia(string $hash): \media\Media {

		return \media\Media::model()
			->select('hash', 'user')
			->whereType('trial-photo')
			->whereHash($hash)
			->whereStatus('!=', \media\Media::DELETED)
			->get();

	}

	/**
	 * Qui ouvre le fichier d'une photo. Tant qu'aucune photo ne porte le hash, seul celui qui l'a déposé le lit : le
	 * panneau d'ajout en montre l'aperçu avant l'enregistrement. Ensuite, la photo seule décide : son participant et
	 * l'équipe du groupe (`Photo::canRead()`), tant que le groupe tient les essais (`Participant::acceptRead()`). Un
	 * participant retiré a perdu ses photos avec lui, un membre qui quitte l'équipe perd le droit de l'équipe.
	 */
	public static function canReadFile(\media\Media $eMedia): bool {

		$eUserOnline = \user\ConnectionLib::getOnline();

		if($eUserOnline->empty()) {
			return FALSE;
		}

		$ePhoto = Photo::model()
			->select(Photo::getSelection())
			->whereHash($eMedia['hash'])
			->get();

		if($ePhoto->empty()) {
			return $eMedia['user']->is($eUserOnline);
		}

		return (
			$ePhoto->canRead() and
			$ePhoto['participant']->acceptRead()
		);

	}

	/**
	 * Les photos d'un participant, indexées par variété puis par critère.
	 */
	public static function getByParticipant(Participant $eParticipant): \Collection {

		return Photo::model()
			->select(Photo::getSelection())
			->whereParticipant($eParticipant)
			->sort(['id' => SORT_ASC])
			->getCollection(index: ['variety', 'criterion', 'id']);

	}

	/**
	 * Le plafond se compte sous le verrou du participant : deux envois simultanés à la cinquième
	 * photo n'en font pas six. L'état de l'essai se relit de même (`ParticipantLib::getForUpdate()`),
	 * puis, sous son verrou, l'existence du critère, qu'un retrait (`CriterionLib::delete()`) emporte.
	 */
	public static function create(Photo $e, bool $corrected = FALSE): void {

		$e->expects(['participant', 'variety', 'criterion']);

		if(
			$e['variety']['trial']->is($e['participant']['trial']) === FALSE or
			$e['criterion']['trial']->is($e['participant']['trial']) === FALSE
		) {
			Photo::fail('variety.trial');
			return;
		}

		if($e['criterion']->acceptPhotos() === FALSE) {
			Photo::fail('criterion.photos');
			return;
		}

		Photo::model()->beginTransaction();

		$eParticipantLocked = ParticipantLib::getForUpdate($e['participant']);

		if($eParticipantLocked->empty()) {

			Photo::model()->commit();
			Photo::fail('participant.deleted');
			return;

		}

		if($eParticipantLocked->acceptSave($corrected) === FALSE) {

			Photo::model()->commit();
			Photo::fail('trial.closed');
			return;

		}

		if(CriterionLib::existAll($e['participant']['trial'], [$e['criterion']['id']]) === FALSE) {

			Photo::model()->commit();
			Photo::fail('criterion.deleted');
			return;

		}

		if(ParticipantVarietyLib::isNotGrown($e['participant'], $e['variety'])) {

			Photo::model()->commit();
			Photo::fail('variety.notGrown');
			return;

		}

		$photos = Photo::model()
			->whereParticipant($e['participant'])
			->whereVariety($e['variety'])
			->whereCriterion($e['criterion'])
			->count();

		if($photos >= Photo::MAX) {

			Photo::model()->commit();
			Photo::fail('hash.max');
			return;

		}

		try {
			parent::create($e);
		} catch(\DuplicateException) {

			Photo::model()->commit();
			Photo::fail('hash.used');
			return;

		}

		Photo::model()->commit();

	}

	/**
	 * La légende ou la date d'une photo, depuis la saisie ou la correction de l'équipe : l'état de
	 * l'essai se relit sous le verrou de sa clôture, comme pour l'ajout.
	 */
	public static function update(Photo $e, array $properties): void {

		Photo::model()->beginTransaction();

		if(self::acceptForUpdate($e) === FALSE) {

			Photo::model()->commit();
			Photo::fail('trial.closed');
			return;

		}

		parent::update($e, $properties);

		Photo::model()->commit();

	}

	/**
	 * Le retrait d'une photo, depuis la saisie ou la correction de l'équipe, sous la même relecture que
	 * sa retouche. Les retraits en masse d'un critère, d'un participant ou d'une variété non cultivée
	 * jugent l'état eux-mêmes et passent par `remove()`.
	 */
	public static function delete(Photo $e): void {

		$e->expects(['id', 'hash', 'participant']);

		Photo::model()->beginTransaction();

		if(self::acceptForUpdate($e) === FALSE) {

			Photo::model()->commit();
			Photo::fail('trial.closed');
			return;

		}

		self::remove($e);

		Photo::model()->commit();

	}

	/**
	 * L'un des deux chemins de la page doit encore accepter l'écriture, le participant et l'essai relus sous
	 * verrou : la saisie du participant, ou la correction de l'équipe.
	 */
	private static function acceptForUpdate(Photo $e): bool {

		$eParticipantLocked = ParticipantLib::getForUpdate($e['participant']);

		return (
			$eParticipantLocked->notEmpty() and
			($eParticipantLocked->assertWrite() or $eParticipantLocked->assertCorrect())
		);

	}

	private static function remove(Photo $e): void {

		Photo::model()->beginTransaction();

		parent::delete($e);

		new PhotoFileLib()->deleteByHash($e['hash']);

		Photo::model()->commit();

		\media\MediaLib::deleteFiles();

	}

	public static function deleteByParticipant(Participant $eParticipant): void {

		self::deleteCollection(
			Photo::model()
				->select(['id', 'hash'])
				->whereParticipant($eParticipant)
				->getCollection()
		);

	}

	public static function deleteByParticipants(\Collection $cParticipant): void {

		self::deleteCollection(
			Photo::model()
				->select(['id', 'hash'])
				->whereParticipant('IN', $cParticipant)
				->getCollection()
		);

	}

	public static function deleteByVariety(Participant $eParticipant, Variety $eVariety): void {

		self::deleteCollection(
			Photo::model()
				->select(['id', 'hash'])
				->whereParticipant($eParticipant)
				->whereVariety($eVariety)
				->getCollection()
		);

	}

	public static function deleteByCriterion(Criterion $eCriterion): void {

		self::deleteCollection(
			Photo::model()
				->select(['id', 'hash'])
				->whereCriterion($eCriterion)
				->getCollection()
		);

	}

	private static function deleteCollection(\Collection $cPhoto): void {

		foreach($cPhoto as $ePhoto) {
			self::remove($ePhoto);
		}

	}

}
?>
