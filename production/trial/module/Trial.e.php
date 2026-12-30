<?php
namespace trial;

class Trial extends TrialElement {

	/**
	 * `type` et `communityType` disent si le groupe peut avoir les essais (`CommunityFeatureLib::accepts()`),
	 * que chaque accept* demande. Les quatre nombres se comptent avec l'essai : la liste et les onglets
	 * les affichent, `acceptUpdatePlant()` lit le premier et `acceptStart()` les trois premiers.
	 */
	public static function getSelection(): array {

		return self::getSelectionDelegate() + [
			'varieties' => new \Sql((string)new VarietyModel()
				->select(['count' => new \Sql('COUNT(*)')])
				->where('s1.trial', new \Sql('m1.id'))
				->getSql(), 'int'),
			'criteria' => new \Sql((string)new CriterionModel()
				->select(['count' => new \Sql('COUNT(*)')])
				->where('s1.trial', new \Sql('m1.id'))
				->getSql(), 'int'),
		] + self::getSelectionProgress();

	}

	/**
	 * Où en sont les saisies d'un essai, sans les fermes qui ont refusé d'y participer.
	 */
	public static function getSelectionProgress(): array {

		return [
			'participants' => new \Sql((string)new ParticipantModel()
				->select(['count' => new \Sql('COUNT(*)')])
				->where('s1.trial', new \Sql('m1.id'))
				->where('s1.declinedAt', NULL)
				->getSql(), 'int'),
			'participantsFinished' => new \Sql((string)new ParticipantModel()
				->select(['count' => new \Sql('COUNT(*)')])
				->where('s1.trial', new \Sql('m1.id'))
				->where('s1.finishedAt', '!=', NULL)
				->getSql(), 'int'),
		];

	}

	/**
	 * L'essai d'une variété ou d'un critère, sans ses deux nombres : leur sous-requête se corrèle sur
	 * `m1`, l'alias que l'essai ne porte que dans sa propre requête, et non dans celle qui le charge
	 * comme délégué.
	 */
	public static function getSelectionDelegate(): array {

		return parent::getSelection() + [
			'community' => ['name', 'type', 'communityType'],
			'plant' => \reference\Plant::getSelection(),
		];

	}

	/**
	 * Lire un essai, c'est être du groupe. Un membre qui n'est pas de l'équipe ne voit pas pour autant
	 * un essai en préparation : c'est un état, que `assertRead()` ajoute pour les écrans.
	 */
	public function canRead(): bool {

		$this->expects(['community']);
		return $this['community']->getMember()->notEmpty();

	}

	public function canWrite(): bool {

		$this->expects(['community']);
		return $this['community']->getMember()->isStaff();

	}

	/**
	 * Un groupe qui éteint les essais n'y écrit plus rien, ni création, ni réglage, ni rangement.
	 * Dans un accept* et non dans canWrite() : l'API ne lit que les accept* (`framework/core/Api.php`).
	 * acceptCreate(), acceptUpdate() et acceptDelete() en héritent (`framework/core/Data.php`).
	 */
	public function acceptWrite(): bool {

		$this->expects(['community']);
		return $this['community']->acceptCommunityFeature('hasCommunityTrial');

	}

	public function acceptRead(): bool {
		return $this->acceptWrite();
	}

	/**
	 * La description publique, la case qui rend l'essai public et ses financeurs ne sont qu'à qui a créé
	 * l'essai (décidé le 2026-12-16) ; le reste de l'essai reste à toute l'équipe. Un essai dont le créateur
	 * a quitté l'équipe ou supprimé son compte garde sa description, que personne ne modifie plus.
	 */
	public function canWritePresentation(): bool {

		$this->expects(['createdBy']);

		return (
			$this->canWrite() and
			$this['createdBy']->notEmpty() and
			$this['createdBy']->is(\user\ConnectionLib::getOnline())
		);

	}

	public function assertWritePresentation(): bool {
		return ($this->canWritePresentation() and $this->acceptWrite());
	}

	/**
	 * La page publique de l'essai, lue sans compte : la case cochée, et une clôture qui l'a publié. L'état
	 * ne la ferme pas, un essai rouvert reste public (`publishedAt`, jamais effacé, décidé le 2026-12-16) ;
	 * un groupe qui éteint les essais la ferme.
	 */
	public function acceptPublicRead(): bool {

		$this->expects(['public', 'publishedAt']);

		return (
			$this->acceptRead() and
			$this['public'] and
			$this['publishedAt'] !== NULL
		);

	}

	// Clôturer publie un essai coché, une seule fois : rouvert puis clôturé de nouveau, il est déjà public.
	public function acceptPublish(): bool {

		$this->expects(['public', 'publishedAt']);

		return (
			$this['public'] and
			$this['publishedAt'] === NULL
		);

	}

	// Les variétés d'un essai désignent des variétés de son espèce : en changer les rendrait fausses.
	public function acceptUpdatePlant(): bool {

		$this->expects(['varieties']);
		return ($this['varieties'] === 0);

	}

	/**
	 * Une espèce que le référentiel a retirée ne propose plus de variétés : l'essai garde les siennes.
	 */
	public function acceptCreateVariety(): bool {

		$this->expects(['varieties', 'plant' => ['status']]);

		return (
			$this->acceptCompose() and
			$this['varieties'] < TrialSetting::VARIETIES_MAX and
			$this['plant']['status'] === \reference\Plant::ACTIVE
		);

	}

	public function acceptCreateCriterion(): bool {

		$this->expects(['criteria']);

		return (
			$this->acceptCompose() and
			$this['criteria'] < TrialSetting::CRITERIA_MAX
		);

	}

	/**
	 * Démarrer demande au moins une variété et un participant ; la note globale suffit comme critère.
	 * Les trois nombres se relisent sous verrou dans `TrialLib::start()`, qui nomme ce qui manque.
	 */
	public function acceptStart(): bool {

		$this->expects(['varieties', 'criteria', 'participants']);

		return (
			$this->acceptWrite() and
			$this->isDraft() and
			$this['varieties'] > 0 and
			$this['criteria'] > 0 and
			$this['participants'] > 0
		);

	}

	public function assertStart(): bool {
		return ($this->canWrite() and $this->acceptStart());
	}

	// L'équipe invite pendant la préparation, et encore une fois l'essai lancé.
	public function acceptInvite(): bool {

		return (
			$this->acceptWrite() and
			($this->isDraft() or $this->isOpen())
		);

	}

	public function assertInvite(): bool {
		return ($this->canWrite() and $this->acceptInvite());
	}

	// Un essai lancé porte la saisie de ses participants : il ne se supprime plus.
	public function acceptDelete(): bool {

		return (
			$this->acceptWrite() and
			$this->isDraft()
		);

	}

	// Les variétés et les critères ne se règlent que pendant la préparation (décidé le 2026-11-11).
	public function acceptCompose(): bool {

		return (
			$this->acceptWrite() and
			$this->isDraft()
		);

	}

	public function assertCompose(): bool {
		return ($this->canWrite() and $this->acceptCompose());
	}

	public function assertCreateVariety(): bool {
		return ($this->canWrite() and $this->acceptCreateVariety());
	}

	public function assertCreateCriterion(): bool {
		return ($this->canWrite() and $this->acceptCreateCriterion());
	}

	// Un essai d'arbres fruitiers compte en arbres ce qu'un essai de légumes compte en plants.
	public function isFruit(): bool {

		$this->expects(['plant' => ['productions']]);
		return $this['plant']->hasProduction(['arboriculture', 'vigne']);

	}

	// Un membre qui n'est pas de l'équipe ne voit un essai qu'une fois lancé.
	public function assertRead(): bool {

		return (
			$this->acceptRead() and
			(
				$this->canWrite() or
				($this->canRead() and $this->isDraft() === FALSE)
			)
		);

	}

	/**
	 * La synthèse se lit dès le démarrage, sur les valeurs saisies jusque-là, et reste après la
	 * clôture. Elle n'est qu'à l'équipe : un participant lit les moyennes par `Participant::assertResults()`.
	 */
	public function acceptSynthesis(): bool {

		return (
			$this->acceptRead() and
			$this->isDraft() === FALSE
		);

	}

	public function assertSynthesis(): bool {
		return ($this->canWrite() and $this->acceptSynthesis());
	}

	/**
	 * L'onglet Participants nomme chaque inscrit, y compris celui qui est anonyme dans le fichier exporté :
	 * il n'est qu'à l'équipe, dans tous les états de l'essai.
	 */
	public function assertParticipants(): bool {
		return ($this->canWrite() and $this->acceptRead());
	}

	public function acceptExport(): bool {
		return $this->acceptSynthesis();
	}

	public function assertExport(): bool {
		return ($this->canWrite() and $this->acceptExport());
	}

	// Clôturer ferme la saisie (`Participant::acceptWrite()`) ; la correction de l'équipe reste ouverte.
	public function acceptClose(): bool {

		return (
			$this->acceptWrite() and
			$this->isOpen()
		);

	}

	public function assertClose(): bool {
		return ($this->canWrite() and $this->acceptClose());
	}

	public function acceptReopen(): bool {

		return (
			$this->acceptWrite() and
			$this->isClosed()
		);

	}

	public function assertReopen(): bool {
		return ($this->canWrite() and $this->acceptReopen());
	}

	// Une relance n'a d'objet que pendant la saisie : elle demande aux participants de la terminer.
	public function acceptRemind(): bool {

		return (
			$this->acceptWrite() and
			$this->isOpen()
		);

	}

	public function assertRemind(): bool {
		return ($this->canWrite() and $this->acceptRemind());
	}

	public function isDraft(): bool {
		return $this['status'] === Trial::DRAFT;
	}

	public function isOpen(): bool {
		return $this['status'] === Trial::OPEN;
	}

	public function isClosed(): bool {
		return $this['status'] === Trial::CLOSED;
	}

	/**
	 * Les saisons que l'essai peut porter : la fenêtre ouverte, et la sienne quand elle en est sortie. Un
	 * essai d'arbres dure des années, et modifier son titre ne doit pas le changer de saison.
	 *
	 * @return int[]
	 */
	public function getSeasons(): array {

		$seasons = TrialSetting::getSeasons();

		if($this->exists() and in_array($this['season'], $seasons, TRUE) === FALSE) {
			$seasons[] = $this['season'];
		}

		return $seasons;

	}

	/**
	 * L'espèce est relue entière : le titre proposé et la vignette en ont besoin, et une espèce retirée
	 * du référentiel ne se choisit plus.
	 *
	 * L'année doit rester dans la fenêtre que le formulaire propose : une saison lointaine, venue d'un
	 * POST forgé ou de l'API, rangerait l'essai hors de toute liste.
	 *
	 * La relance part avant une date : sans date, il n'y a rien à relancer.
	 *
	 * Un essai annoncé anonyme aux participants le reste une fois lancé : ils ont saisi sur cette
	 * promesse.
	 *
	 * L'objet et le message d'une relance de l'équipe ne sont pas des colonnes : ils ne valent que pour
	 * l'envoi (`TrialLib::getPropertiesRemind()`). Sans colonne, `build()` ne joue que les étapes
	 * déclarées ici, et c'est le contrôle qui reçoit le premier la valeur postée, telle quelle :
	 * il refuse ce qui n'est pas une chaîne avant que l'objet soit ramené à une ligne, qui part en
	 * en-tête de l'e-mail.
	 */
	public static function properties(\PropertyList $l): void {

		$l->property('plant')
			->addAfterCheck('active', function(\reference\Plant &$ePlant): bool {

				$ePlant = \reference\PlantLib::getById($ePlant);

				return (
					$ePlant->notEmpty() and
					$ePlant['status'] === \reference\Plant::ACTIVE
				);

			})
			// Un essai créé sur une espèce écartée depuis garde la sienne : le panneau de modification
			// la reposte tant qu'il n'a pas de variété, et le nom ou la saison s'y changent encore.
			->addAfterCheck('proposed', function(\reference\Plant $ePlant): bool {

				if(self::acceptPlant($ePlant)) {
					return TRUE;
				}

				return (
					$this->exists() and
					TrialLib::getById($this['id'])['plant']->is($ePlant)
				);

			});

		$l->property('name')
			->addAfterCast('spaces', function(?string &$value): bool {

				if($value !== NULL) {
					$value = preg_replace('/\s+/u', ' ', $value);
				}

				return TRUE;

			});

		$l->property('season')
			->addAfterCheck('range', function(int $value): bool {
				return in_array($value, $this->getSeasons(), TRUE);
			});

		$l->property('deadline')
			->required(fn(\PropertyList $l): bool => (
				$l->isBuilt('reminder') and
				$this['reminder']
			));

		// Sans relance, le nombre de jours ne s'écrit pas et garde sa valeur : le champ masqué part
		// quand même au formulaire, vide ou non. `required` passe avant le saut, d'où sa condition.
		$l->property('reminderDays')
			->required(fn(\PropertyList $l): bool => (
				$l->isBuilt('reminder') and
				$this['reminder']
			))
			->addBeforeCast('ignored', function(mixed $value, \PropertyList $l): bool {

				if(
					$l->isBuilt('reminder') and
					$this['reminder'] === FALSE
				) {
					throw new \PropertySkip();
				}

				return TRUE;

			})
			->addAfterCheck('passed', function(int $value, \PropertyList $l): bool {

				if(
					$l->isBuilt(['reminder', 'deadline']) === FALSE or
					$this['reminder'] === FALSE
				) {
					return TRUE;
				}

				// Un essai dont la relance est déjà réglée ainsi se modifie sans être jugé : sa relance a pu
				// partir, ou sa date limite passer, sans que le titre ou la présentation y soient pour rien.
				if($this->exists()) {

					$eTrialBefore = TrialLib::getById($this['id']);

					if(
						$eTrialBefore['reminder'] and
						$eTrialBefore['reminderDays'] === $value and
						$eTrialBefore['deadline'] === $this['deadline']
					) {
						return TRUE;
					}

				}

				// La tâche ne passe qu'une fois par jour, le matin (`trial/cron/remind` dans la crontab) : une
				// relance réglée pour aujourd'hui ne partirait que si l'on enregistre avant son passage. Le
				// jour même se refuse donc toujours, plutôt que de promettre une relance selon l'heure.
				$remindOn = date('Y-m-d', strtotime($this['deadline'].' -'.$value.' days'));

				return ($remindOn > \Clock::date());

			});

		$l->property('reminderSubject')
			->required()
			->replaceCheck(fn(mixed $value): bool => self::checkReminderText($value, TrialSetting::REMINDER_SUBJECT_MAX))
			->addAfterCheck('spaces', function(string &$value): bool {

				$value = trim(preg_replace('/\s+/u', ' ', $value));

				return TRUE;

			})
			->replaceSet(function(string $value): void {
				$this['reminderSubject'] = $value;
			});

		$l->property('reminderMessage')
			->required()
			->replaceCheck(fn(mixed $value): bool => self::checkReminderText($value, TrialSetting::REMINDER_MESSAGE_MAX))
			->replaceSet(function(string $value): void {
				$this['reminderMessage'] = $value;
			});

		// Les financeurs ne sont pas une colonne : construits ensemble depuis leurs rangs postés
		// (`FunderLib::buildForTrial()`), ils s'écrivent avec l'essai, sous son verrou (`TrialLib::update()`).
		// Un envoi sans la liste ne touche pas aux financeurs : le formulaire la poste toujours, ligne d'ajout comprise.
		$l->property('funders')
			->addBeforeCast('missing', function(mixed $value): bool {

				if($value === NULL) {
					throw new \PropertySkip();
				}

				return TRUE;

			})
			->replaceCheck(fn(mixed $value): bool => is_array($value))
			->replaceSet(function(array $value): void {
				$this['funders'] = FunderLib::buildForTrial($this, $value);
			});

		$l->property('anonymous')
			->addAfterCheck('started', function(bool $value): bool {

				return (
					$value or
					$this->exists() === FALSE or
					$this['anonymous'] === FALSE or
					$this->isDraft()
				);

			});

	}

	/**
	 * Les espèces que la création d'un essai propose, les mêmes que sa recherche
	 * (`TrialSetting::PLANT_PRODUCTIONS`, `TrialSetting::PLANT_EXCLUDED`).
	 */
	public static function acceptPlant(\reference\Plant $ePlant): bool {

		$ePlant->expects(['fqn']);

		if(in_array($ePlant['fqn'], TrialSetting::PLANT_EXCLUDED, TRUE)) {
			return FALSE;
		}

		return $ePlant->hasProduction(TrialSetting::PLANT_PRODUCTIONS);

	}

	private static function checkReminderText(mixed $value, int $max): bool {

		return (
			is_string($value) and
			mb_strlen($value) <= $max
		);

	}

}
?>
