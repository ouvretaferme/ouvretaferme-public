<?php
namespace trial;

class ParticipantVarietyLib extends ParticipantVarietyCrud {

	public static function getByParticipant(Participant $eParticipant): \Collection {

		return ParticipantVariety::model()
			->select(ParticipantVariety::getSelection())
			->whereParticipant($eParticipant)
			->getCollection(index: 'variety');

	}

	// Une ligne n'existe que pour une variété non cultivée (`updateNotGrown()`).
	public static function isNotGrown(Participant $eParticipant, Variety $eVariety): bool {

		return ParticipantVariety::model()
			->whereParticipant($eParticipant)
			->whereVariety($eVariety)
			->exists();

	}

	/**
	 * Une variété non cultivée n'a plus rien à dire : ses valeurs et ses photos s'effacent dans la
	 * même transaction, et l'écran demande d'abord confirmation en disant combien. Une ligne ne reste
	 * que pour une variété non cultivée.
	 *
	 * Le verrou du participant tient la déclaration à l'écart des écritures de valeurs et de photos,
	 * qui le prennent aussi : aucune ne se glisse entre l'effacement et la ligne posée, et deux
	 * déclarations simultanées ne créent pas deux fois la ligne. L'état de l'essai se relit de même
	 * (`ParticipantLib::getForUpdate()`) : une déclaration validée pendant la clôture n'efface rien après elle.
	 */
	public static function updateNotGrown(Participant $eParticipant, Variety $eVariety, bool $notGrown, bool $corrected): void {

		ParticipantVariety::model()->beginTransaction();

		$eParticipantLocked = ParticipantLib::getForUpdate($eParticipant);

		// Retiré par l'équipe pendant la saisie : sa ligne ne revient pas sans lui.
		if($eParticipantLocked->empty()) {

			ParticipantVariety::model()->commit();
			ParticipantVariety::fail('participant.deleted');
			return;

		}

		if($eParticipantLocked->acceptSave($corrected) === FALSE) {

			ParticipantVariety::model()->commit();
			ParticipantVariety::fail('trial.closed');
			return;

		}

		$eParticipantVariety = ParticipantVariety::model()
			->select(ParticipantVariety::getSelection())
			->whereParticipant($eParticipant)
			->whereVariety($eVariety)
			->option('for-update')
			->get();

		if($notGrown) {

			PhotoLib::deleteByVariety($eParticipant, $eVariety);
			ValueLib::deleteByVariety($eParticipant, $eVariety);

			if($eParticipantVariety->empty()) {

				// Rien n'est posté ici que build() vérifierait : le participant et la variété sont relus
				// par la page, le reste est posé par le serveur.
				self::create(new ParticipantVariety([
					'participant' => $eParticipant,
					'variety' => $eVariety,
					'notGrown' => TRUE,
					'correctedBy' => $corrected ? \user\ConnectionLib::getOnline() : new \user\User(),
					'correctedAt' => $corrected ? \Clock::datetime() : NULL,
				]));

			}

		} else if($eParticipantVariety->notEmpty()) {
			self::delete($eParticipantVariety);
		}

		ParticipantVariety::model()->commit();

		\media\MediaLib::deleteFiles();

	}

	public static function deleteByParticipant(Participant $eParticipant): void {

		$cParticipantVariety = ParticipantVariety::model()
			->select('id')
			->whereParticipant($eParticipant)
			->getCollection();

		foreach($cParticipantVariety as $eParticipantVariety) {
			self::delete($eParticipantVariety);
		}

	}

	// Les lignes d'un essai supprimé, en masse avec ses participants (`ParticipantLib::deleteByTrial()`).
	public static function deleteByParticipants(\Collection $cParticipant): void {

		ParticipantVariety::model()
			->whereParticipant('IN', $cParticipant)
			->delete();

	}

}
?>
