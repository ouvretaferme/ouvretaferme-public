<?php
namespace trial;

/**
 * Une photo d'une case. Le fichier est déposé d'abord par `/media/:put`, qui rend son hash ; la ligne
 * ne se crée que sur un hash que l'utilisateur connecté a déposé lui-même, sous le type des photos
 * d'essai, et qu'aucune autre photo ne porte.
 */
class Photo extends PhotoElement {

	const MAX = 5;

	public static function getSelection(): array {

		return parent::getSelection() + [
			'participant' => Participant::getSelection(),
			'criterion' => ['type', 'hasPhotos'],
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

	public function canCorrect(): bool {

		$this->expects(['participant']);
		return $this['participant']->canCorrect();

	}

	public function acceptCorrect(): bool {

		$this->expects(['participant']);
		return $this['participant']->acceptCorrect();

	}

	public static function properties(\PropertyList $l): void {

		$l->property('hash')
			->addAfterCheck('owner', function(string $hash): bool {

				return \media\Media::model()
					->whereUser(\user\ConnectionLib::getOnline())
					->whereType('trial-photo')
					->whereHash($hash)
					->whereStatus('!=', \media\Media::DELETED)
					->exists();

			})
			// Deux photos sur le même fichier : retirer l'une effacerait le média de l'autre.
			->addAfterCheck('used', function(string $hash): bool {

				return Photo::model()
					->whereHash($hash)
					->exists() === FALSE;

			});

		$l->property('takenAt')
			->addAfterCheck('future', function(string $date): bool {
				return $date <= \Clock::date();
			});

	}

}
?>
