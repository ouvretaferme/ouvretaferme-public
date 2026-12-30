<?php
namespace network;

class Producer extends ProducerElement {

	// Le droit et l'état d'une fiche se lisent sur son réseau, chargé avec elle.
	public static function getSelection(): array {

		return parent::getSelection() + [
			'community' => ['name', 'type', 'communityType', 'status']
		];

	}

	// La fiche est lue et écrite par l'équipe du réseau qui la tient, jamais par la ferme elle-même, et seul un
	// réseau en tient : l'équipe d'une ferme ne lit pas une fiche posée sous sa structure.
	public function canRead(): bool {

		$this->expects(['community' => ['type', 'communityType']]);

		return (
			$this['community']->isNetwork() and
			$this['community']->getMember()->isStaff()
		);

	}

	/**
	 * La fiche s'ouvre à l'équipe du réseau et, sans ce que l'équipe seule lit, aux autres membres du réseau quand la
	 * ferme est rattachée et leur ouvre son profil.
	 */
	public function canReadProfile(): bool {

		return (
			$this->canRead() or (
				$this['community']->isNetwork() and
				$this['community']->canRead() and
				$this->isLinked() and
				$this['structureProducer']->canReadProfile()
			)
		);

	}

	// Héritage coupé : une fiche neuve n'a pas encore d'état, seul celui du réseau compte.
	public function acceptCreate(): bool {

		$this->expects(['community' => ['status']]);

		return $this['community']->active();

	}

	// Un réseau fermé ne suit plus aucune ferme, et une ferme qui a quitté le réseau ne s'écrit plus.
	public function acceptWrite(): bool {

		$this->expects(['status', 'community' => ['status']]);

		return (
			$this['community']->active() and
			$this['status'] === Producer::ACTIVE
		);

	}

	// Une ferme rattachée au réseau par un rattachement qui vaut encore se nomme sur Ouvretaferme : l'équipe du réseau
	// ne l'écrit pas, et elle ne sort du réseau qu'en se détachant.
	public function isLinked(): bool {

		$this->expects(['community', 'structureProducer']);

		if($this->offsetExists('linked') === FALSE) {
			ProducerLib::fillLinked($this['community'], new \Collection([$this]));
		}

		return $this['linked'];

	}

	public function acceptUpdate(): bool {

		return (
			$this->acceptWrite() and
			$this->isLinked() === FALSE
		);

	}

	public function acceptUpdateStatus(): bool {

		return $this->acceptUpdate();

	}

	// Une ferme rattachée sort du réseau par la main de qui l'administre (`structure/community:doExcludeStructure`), une
	// ferme que le réseau tient lui-même par toute l'équipe (`acceptUpdateStatus()`).
	public function canExclude(): bool {

		return (
			$this->canRead() and
			$this['community']->canManage()
		);

	}

	public function acceptExclude(): bool {

		return (
			$this->acceptWrite() and
			$this->isLinked()
		);

	}

	// L'invitation à partager les données de production part au nom du réseau chez les administrateurs de la ferme :
	// seuls ceux qui règlent ce que le réseau demande l'envoient.
	public function canInviteProduction(): bool {

		return (
			$this->canRead() and
			$this['community']->canManage()
		);

	}

	/**
	 * Une ferme rattachée qui ne partage pas ses données de production, dans un réseau qui les demande. L'invitation
	 * elle-même attend son délai (`acceptInviteProduction()`) : entre deux, le geste reste à l'écran sans s'ouvrir.
	 */
	public function isProductionInvitable(): bool {

		return (
			$this->acceptWrite() and
			$this->isLinked() and
			$this['sharesProduction'] === FALSE and
			$this['community']->askedCommunityAudiences('shareProduction') !== []
		);

	}

	public function acceptInviteProduction(): bool {

		return (
			$this->isProductionInvitable() and
			\structure\Affiliation::acceptProductionInvitation($this['productionInvitedAt'])
		);

	}

	// « Choisir » une ancienne ferme au formulaire d'une ferme neuve la fait revenir (`ProducerLib::restore()`).
	public function acceptRestore(): bool {

		$this->expects(['status', 'community' => ['status']]);

		return (
			$this['community']->active() and
			$this['status'] === Producer::INACTIVE
		);

	}

	public static function properties(\PropertyList $l): void {

		$l->property('status')
			->addAfterCheck('inactive', fn(?string $status): bool => ($status === Producer::INACTIVE));

	}

}
?>
