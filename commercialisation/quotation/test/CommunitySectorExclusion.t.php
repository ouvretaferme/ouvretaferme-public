<?php
namespace quotation;

require_once __DIR__.'/ResponseRoute.t.php';

/**
 * L'interrupteur d'une filière dans les réglages d'un réseau (`community:doUpdateSectorExclusion`).
 *
 * Ce qui est tenu ici :
 *
 *   - une filière de Ouvretaferme s'éteint puis se rallume pour ce réseau seul, et le même geste envoyé deux
 *     fois ne change rien de plus ;
 *   - une filière du réseau, la sienne ou celle d'un autre, ne s'éteint pas, et une filière inconnue est refusée ;
 *   - ni le conseiller du réseau, ni l'administrateur d'un autre n'y change l'état d'une filière.
 *
 * Le réseau est G7 de `structure\FixtureLib`, et G3 l'autre réseau.
 *
 * Lancement : dev/test package=quotation file=CommunitySectorExclusion
 */
class CommunitySectorExclusionTest extends ResponseRouteTest {

	const ADMIN = 'decor.g7.admin@example.org';

	/** Membre de G3, que `addMembership()` fait entrer dans G7 sans l'administrer. */
	const MEMBER = 'decor.f1.admin@example.org';

	/** Hors de G7, que `addMembership()` fait administrer G3. */
	const ADMIN_OTHER = 'decor.f1.planning@example.org';

	protected function getNetwork(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::G7);
	}

	private function getNetworkOther(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::G3);
	}

	private function updateExclusion(int $sector, bool $active, string $email = self::ADMIN): string {

		return $this->callRoute('POST', 'quotation/community:doUpdateSectorExclusion', $this->getUser($email), post: [
			'id' => (string)$this->getNetwork()['id'],
			'sector' => (string)$sector,
			'active' => $active ? '1' : '0',
		])[0];

	}

	/** Une filière de Ouvretaferme que ni G7 ni G3 n'ont éteinte. */
	private function getSectorGeneral(): Sector {

		$exclusions = SectorLib::getExclusions($this->getNetwork()) + SectorLib::getExclusions($this->getNetworkOther());

		return SectorLib::getByCommunity($this->getNetwork())
			->find(fn(Sector $eSector) => (
				$eSector['community']->empty() and
				array_key_exists($eSector['id'], $exclusions) === FALSE
			), limit: 1, default: new Sector());

	}

	private function createSector(\structure\Structure $eStructureCommunity, string $name): Sector {

		SectorLib::createByCommunity($eStructureCommunity, ['name' => $name]);

		return Sector::model()
			->select(['id', 'name'])
			->whereCommunity($eStructureCommunity)
			->whereName($name)
			->get();

	}

	private function isDisabled(Sector $eSector, \structure\Structure $eStructureCommunity): bool {
		return array_key_exists($eSector['id'], SectorLib::getExclusions($eStructureCommunity));
	}

	public function testSwitch(): void {

		$eSector = $this->getSectorGeneral();

		if($this->assertDecorPresent($eSector->notEmpty(), 'une filière de Ouvretaferme allumée pour G7 et pour G3') === FALSE) {
			return;
		}

		foreach(['éteint' => FALSE, 'éteint encore' => FALSE, 'rallume' => TRUE, 'rallume encore' => TRUE] as $case => $active) {

			$this->assertEquals(\ReloadAction::class, $this->updateExclusion($eSector['id'], $active), 'l\'administrateur '.$case.' la filière');
			$this->assertEquals($active === FALSE, $this->isDisabled($eSector, $this->getNetwork()), 'la filière a l\'état demandé quand il l\''.$case);
			$this->assertFalse($this->isDisabled($eSector, $this->getNetworkOther()), 'et reste allumée pour l\'autre réseau');

		}

	}

	public function testSectorOfANetworkIsRefused(): void {

		$eSectorOwn = $this->createSector($this->getNetwork(), 'zzTest filière du réseau');
		$eSectorOther = $this->createSector($this->getNetworkOther(), 'zzTest filière d\'un autre');

		$this->assertEquals(\NotExpectedAction::class, $this->updateExclusion($eSectorOwn['id'], FALSE), 'la filière du réseau se supprime, elle ne s\'éteint pas');
		$this->assertEquals(\NotExpectedAction::class, $this->updateExclusion($eSectorOther['id'], FALSE), 'celle d\'un autre réseau est refusée');
		$this->assertEquals(\NotExpectedAction::class, $this->updateExclusion((int)Sector::model()->getValue(new \Sql('MAX(id)', 'int')) + 1000, FALSE), 'une filière inconnue aussi');

		$this->assertFalse($this->isDisabled($eSectorOwn, $this->getNetwork()), 'rien n\'est écrit pour la sienne');
		$this->assertFalse($this->isDisabled($eSectorOther, $this->getNetwork()), 'ni pour l\'autre');

	}

	public function testOnlyTheAdministratorSwitches(): void {

		$eSector = $this->getSectorGeneral();

		if($this->assertDecorPresent($eSector->notEmpty(), 'une filière de Ouvretaferme allumée pour G7') === FALSE) {
			return;
		}

		$this->addMembership(self::ADMIN_OTHER, \structure\FixtureLib::G3, 'admin');

		$this->assertEquals(\NotAllowedAction::class, $this->updateExclusion($eSector['id'], FALSE, self::ADMIN_OTHER), 'l\'administrateur d\'un autre réseau n\'éteint rien');

		$this->addMembership(self::MEMBER, \structure\FixtureLib::G7, 'advisor');

		$this->assertEquals(\NotAllowedAction::class, $this->updateExclusion($eSector['id'], FALSE, self::MEMBER), 'ni le conseiller du réseau');
		$this->assertFalse($this->isDisabled($eSector, $this->getNetwork()), 'la filière reste allumée');

		$this->assertEquals(\ReloadAction::class, $this->updateExclusion($eSector['id'], FALSE), 'le même envoi passe pour l\'administrateur du réseau');

	}

}
?>
