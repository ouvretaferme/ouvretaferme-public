<?php
namespace trial;

/**
 * Un membre du groupe invité à un essai. Le droit de saisir tient à cette ligne et non à l'adhésion :
 * une personne qui quitte le groupe garde sa saisie, et seule l'équipe la retire de l'essai.
 */
class Participant extends ParticipantElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'trial' => Trial::getSelectionDelegate(),
			'user' => ['firstName', 'lastName', 'email', 'status'],
		];

	}

	public function isMine(): bool {

		$this->expects(['user']);
		return $this['user']->is(\user\ConnectionLib::getOnline());

	}

	public function canRead(): bool {

		return (
			$this->isMine() or
			$this->canCorrect()
		);

	}

	public function canWrite(): bool {
		return $this->isMine();
	}

	// L'équipe invite : c'est elle qui choisit qui participe.
	public function canCreate(): bool {

		$this->expects(['trial']);
		return $this['trial']->canWrite();

	}

	// Le participant quitte l'essai, l'équipe l'en retire.
	public function canDelete(): bool {

		return (
			$this->isMine() or
			$this->canCorrect()
		);

	}

	public function canCorrect(): bool {

		$this->expects(['trial']);
		return $this['trial']->canWrite();

	}

	public function acceptCreate(): bool {

		$this->expects(['trial']);
		return $this['trial']->acceptInvite();

	}

	public function acceptRead(): bool {

		$this->expects(['trial']);

		return (
			$this['trial']->acceptWrite() and
			$this['trial']->isDraft() === FALSE
		);

	}

	// Rien ne se saisit avant d'avoir commencé (`acceptStart()`), ce qui efface aussi « Ne pas participer ».
	public function acceptWrite(): bool {

		return (
			$this->isTrialOpen() and
			$this->isStarted()
		);

	}

	/**
	 * La correction reste ouverte après la clôture : l'équipe rattrape une erreur avant de publier. Elle ne saisit pas
	 * à la place de qui ne participe pas.
	 */
	public function acceptCorrect(): bool {

		$this->expects(['trial']);

		return (
			$this['trial']->acceptWrite() and
			($this['trial']->isOpen() or $this['trial']->isClosed()) and
			$this->isDeclined() === FALSE
		);

	}

	// L'un des deux chemins d'une même écriture : la correction de l'équipe, ou la saisie du participant.
	public function acceptSave(bool $corrected): bool {
		return $corrected ? $this->acceptCorrect() : $this->acceptWrite();
	}

	private function isTrialOpen(): bool {

		$this->expects(['trial']);

		return (
			$this['trial']->acceptWrite() and
			$this['trial']->isOpen()
		);

	}

	// Quitter ou retirer se fait à tout moment, même après la clôture.
	public function acceptDelete(): bool {

		$this->expects(['trial']);
		return $this['trial']->acceptWrite();

	}

	// Commencer sa saisie, c'est aussi changer d'avis après « Ne pas participer ».
	public function acceptStart(): bool {

		return (
			$this->isTrialOpen() and
			$this->isStarted() === FALSE
		);

	}

	// Une saisie commencée se quitte (`acceptDelete()`), ce qui l'efface.
	public function acceptDecline(): bool {

		return (
			$this->isTrialOpen() and
			$this->isStarted() === FALSE and
			$this->isDeclined() === FALSE
		);

	}

	public function acceptFinish(): bool {

		return (
			$this->acceptWrite() and
			$this->isFinished() === FALSE
		);

	}

	// Un essai que l'équipe veut anonyme l'est pour tous : le choix du participant n'y a plus d'objet.
	public function acceptUpdateAnonymous(): bool {

		$this->expects(['trial']);

		return (
			$this['trial']->acceptWrite() and
			($this['trial']->isOpen() or $this['trial']->isClosed()) and
			$this['trial']['anonymous'] === FALSE and
			$this->isDeclined() === FALSE
		);

	}

	/**
	 * La saisie s'ouvre à qui est invité, même après « Ne pas participer », pour changer d'avis. Commencée, elle se
	 * relit encore une fois l'essai clôturé ; jamais commencée, elle n'a plus rien à montrer.
	 */
	public function acceptEntry(): bool {

		return (
			$this->acceptRead() and
			($this->isTrialOpen() or $this->isStarted())
		);

	}

	public function assertEntry(): bool {
		return ($this->isMine() and $this->acceptEntry());
	}

	/**
	 * Les moyennes d'un essai clôturé, publié ou non (décidé le 2026-12-23, étendu aux essais publiés le
	 * 2026-12-26) : à qui a commencé sa saisie, même restée vide, et non à qui n'a pas répondu à l'invitation ou ne
	 * participe pas. Un essai rouvert les referme : changer sa note en dirait l'effet sur la moyenne.
	 */
	public function acceptResults(): bool {

		$this->expects(['trial']);

		return (
			$this->acceptRead() and
			$this['trial']->isClosed() and
			$this->isStarted()
		);

	}

	public function assertResults(): bool {
		return ($this->isMine() and $this['trial']->canRead() and $this->acceptResults());
	}

	// La saisie attend encore quelque chose, à commencer par son début : terminée, ou l'essai clôturé, elle ne fait plus que se relire.
	public function isEntryPending(): bool {

		return (
			$this->isTrialOpen() and
			$this->isDeclined() === FALSE and
			$this->isFinished() === FALSE
		);

	}

	public function assertWrite(): bool {
		return ($this->canWrite() and $this->acceptWrite());
	}

	public function assertCorrect(): bool {
		return ($this->canCorrect() and $this->acceptCorrect());
	}

	public function assertDelete(): bool {
		return ($this->canDelete() and $this->acceptDelete());
	}

	public function isAnonymous(): bool {

		$this->expects(['anonymous', 'trial']);

		return (
			$this['anonymous'] or
			$this['trial']['anonymous']
		);

	}

	public function isStarted(): bool {

		$this->expects(['startedAt']);
		return $this['startedAt'] !== NULL;

	}

	public function isFinished(): bool {

		$this->expects(['finishedAt']);
		return $this['finishedAt'] !== NULL;

	}

	public function isDeclined(): bool {

		$this->expects(['declinedAt']);
		return $this['declinedAt'] !== NULL;

	}

	/**
	 * Le seul endroit qui tranche le nom affiché d'un participant, sur une page comme dans l'export.
	 *
	 * Encodé pour une page, ou en texte brut pour l'export (`$html = FALSE`), que `CsvAction` écrit tel
	 * quel. L'équipe de l'essai lit toujours le vrai nom (`$forTeam`) : l'anonymat vaut entre
	 * participants et pour le public.
	 */
	public function getName(bool $html = TRUE, bool $forTeam = FALSE): string {

		$this->expects(['number']);

		if($this->isAnonymous() and $forTeam === FALSE) {
			return s("Participant {value}", $this['number']);
		}

		if($html) {
			return $this['user']->getName();
		}

		$this['user']->expects(['firstName', 'lastName']);

		return ($this['user']['firstName'] === NULL) ?
			$this['user']['lastName'] :
			$this['user']['firstName'].' '.$this['user']['lastName'];

	}

}
?>
