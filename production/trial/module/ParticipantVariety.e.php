<?php
namespace trial;

/**
 * Une variété qu'un participant déclare non cultivée. Les droits sont ceux de sa saisie.
 */
class ParticipantVariety extends ParticipantVarietyElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'participant' => Participant::getSelection(),
		];

	}

	public function canRead(): bool {

		$this->expects(['participant']);
		return $this['participant']->canRead();

	}

	public function canWrite(): bool {

		$this->expects(['participant']);
		return $this['participant']->canWrite();

	}

	public function acceptWrite(): bool {

		$this->expects(['participant']);
		return $this['participant']->acceptWrite();

	}

}
?>
