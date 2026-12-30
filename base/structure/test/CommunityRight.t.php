<?php
namespace structure;

/**
 * Ce que la déclaration de `CommunityRightLib` fait des publics par type.
 *
 * L'inventaire de la déclaration est dans `CommunityRightSentinel.t.php`. Ici, les comportements
 * qui s'en dérivent et qu'aucun écran ne montre tous à la fois : la demande posée à la création d'un groupe, le réseau
 * qui ne partage la production qu'avec son équipe, dont l'équipe lit les ateliers de toutes ses fermes, et le
 * parcours de démarrage qui gagne une étape.
 *
 * ⚠️ Les éléments construits en mémoire portent leur ligne `Community` : sans id,
 * `Structure::community()` ne saurait pas où la chercher.
 *
 * Lancement : dev/test package=structure file=CommunityRight
 */
class CommunityRightTest extends \Test {

	private function getGroup(string $communityType): Structure {

		return new Structure([
			'type' => Structure::COMMUNITY,
			'communityType' => $communityType,
			'community' => new Community([
				'shareProduction' => \Set::fromArray([Community::STAFF]),
				'shareProductionExport' => \Set::fromArray([]),
			]),
		]);

	}

	/**
	 * Un réseau ne partage la production qu'avec son équipe (décidé le 2026-12-17) : un bit des
	 * producteurs resté en base n'y ouvre rien. Une formation garde ses deux publics, imposés.
	 *
	 * ⚠️ Les colonnes portent les deux publics, comme une ligne d'avant la reprise : c'est ce qui rend
	 * le contrôle capable d'échouer.
	 */
	public function testNetworkSharesProductionWithStaffOnly(): void {

		$both = \Set::fromArray([Community::STAFF, Community::MEMBER]);

		$eStructureNetwork = $this->getGroup(Structure::NETWORK);
		$eStructureNetwork['community']['shareProduction'] = \Set::fromArray([Community::STAFF, Community::MEMBER]);

		$this->assertEquals([Community::STAFF], $eStructureNetwork->getCommunityRightAudiences('shareProduction'), 'réseau : l\'équipe seule se règle');
		$this->assertEquals([Community::STAFF], CommunityRightLib::getGranted($eStructureNetwork, 'shareProduction', $both), 'réseau : le bit des producteurs n\'accorde rien');
		$this->assertEquals([Community::STAFF], CommunityRightLib::getAsked($eStructureNetwork, 'shareProduction'), 'réseau : le bit des producteurs ne se demande pas');
		$this->assertFalse(CommunityRightLib::grants($eStructureNetwork, 'shareProduction', $both, Community::MEMBER, [Community::STAFF]), 'réseau : un producteur ne lit pas un pair');
		$this->assertTrue(CommunityRightLib::grants($eStructureNetwork, 'shareProduction', $both, Community::STAFF, [Community::MEMBER]), 'réseau : l\'équipe lit');

		$eStructureNetworkMember = $this->getGroup(Structure::NETWORK);
		$eStructureNetworkMember['community']['shareProduction'] = \Set::fromArray([Community::MEMBER]);

		$this->assertFalse(CommunityRightLib::isAsked($eStructureNetworkMember, 'shareProduction'), 'réseau : le bit des producteurs seul ne vaut pas demande');

		$this->assertEquals(CommunityRightLib::ABSENT, CommunityRightLib::getRegime($eStructureNetwork, 'shareProductionExport'), 'réseau : plus de copie du plan de culture');
		$this->assertEquals([], CommunityRightLib::getGranted($eStructureNetwork, 'shareProductionExport', $both), 'réseau : la copie n\'accorde rien, bits posés');
		$this->assertFalse(in_array('shareProductionExport', CommunityRightLib::getRights($eStructureNetwork), TRUE), 'réseau : la copie quitte les écrans de réglage');

		$eStructureEducation = $this->getGroup(Structure::EDUCATION);

		$this->assertEquals([Community::STAFF, Community::MEMBER], $eStructureEducation->getCommunityRightAudiences('shareProduction'), 'formation : les deux publics');
		$this->assertEquals([Community::STAFF, Community::MEMBER], CommunityRightLib::getGranted($eStructureEducation, 'shareProduction', $both), 'formation : imposé aux deux publics');
		$this->assertTrue(CommunityRightLib::grants($eStructureEducation, 'shareProduction', $both, Community::MEMBER, [Community::STAFF]), 'formation : la ferme apportée par l\'équipe atteint les étudiants');
		$this->assertEquals([Community::STAFF], CommunityRightLib::getGranted($eStructureEducation, 'shareProductionExport', new \Set(0)), 'formation : la copie reste imposée aux formateurs');

	}

	/**
	 * L'équipe d'un réseau lit les ateliers et les surfaces d'une ferme qui ne lui accorde rien (décidé le 2026-12-24),
	 * pas son plan de culture. Un producteur du réseau, un étudiant et un groupe comptable gardent ce que le partage de la
	 * production leur ouvre.
	 */
	public function testNetworkStaffReadsEverySystem(): void {

		$none = new \Set();
		$both = \Set::fromArray([Community::STAFF, Community::MEMBER]);

		$eStructureNetwork = $this->getGroup(Structure::NETWORK);

		$this->assertTrue(CommunityRightLib::readsSystem($eStructureNetwork, $none, Community::STAFF, [Community::MEMBER]), 'réseau : l\'équipe lit les ateliers sans accord');
		$this->assertFalse(CommunityRightLib::grants($eStructureNetwork, 'shareProduction', $none, Community::STAFF, [Community::MEMBER]), 'réseau : pas le plan de culture');
		$this->assertFalse(CommunityRightLib::readsSystem($eStructureNetwork, $none, Community::MEMBER, [Community::MEMBER]), 'réseau : un producteur ne lit pas un pair');
		$this->assertFalse(CommunityRightLib::readsSystem($eStructureNetwork, $both, Community::MEMBER, [Community::STAFF]), 'réseau : même bits posés');

		$eStructureEducation = $this->getGroup(Structure::EDUCATION);

		$this->assertTrue(CommunityRightLib::readsSystem($eStructureEducation, $none, Community::STAFF, [Community::MEMBER]), 'formation : l\'équipe lit la ferme d\'un étudiant');
		$this->assertTrue(CommunityRightLib::readsSystem($eStructureEducation, $none, Community::MEMBER, [Community::STAFF]), 'formation : un étudiant lit une ferme de l\'équipe');
		$this->assertFalse(CommunityRightLib::readsSystem($eStructureEducation, $none, Community::MEMBER, [Community::MEMBER]), 'formation : pas celle d\'un autre étudiant');

		$eStructureAccounting = $this->getGroup(Structure::ACCOUNTING);

		$this->assertFalse(CommunityRightLib::readsSystem($eStructureAccounting, $both, Community::STAFF, [Community::MEMBER]), 'groupe comptable : l\'équipe n\'en lit rien');

	}

	/**
	 * Ce que le formulaire d'une ferme qui entre allume d'avance : la demande du groupe, sauf l'accès d'un réseau aux
	 * données de production, demandé dans les deux groupes.
	 */
	public function testPrechecked(): void {

		$eStructureNetwork = $this->getGroup(Structure::NETWORK);

		$this->assertEquals([Community::STAFF], CommunityRightLib::getAsked($eStructureNetwork, 'shareProduction'), 'le témoin : le réseau demande la production');
		$this->assertEquals([], CommunityRightLib::getPrechecked($eStructureNetwork, 'shareProduction'), 'réseau : la ferme l\'allume elle-même');

		$eStructureEducation = $this->getGroup(Structure::EDUCATION);

		$this->assertEquals(CommunityRightLib::getAsked($eStructureEducation, 'shareProduction'), CommunityRightLib::getPrechecked($eStructureEducation, 'shareProduction'), 'formation : rien ne change');
		$this->assertEquals([Community::STAFF, Community::MEMBER], CommunityRightLib::getGranted($eStructureEducation, 'shareProduction', new \Set()), 'formation : la production reste lue, quoi que porte le rattachement');

	}

	/**
	 * La création n'écrit aucune demande, sur une ligne `Community` refaite dans la transaction.
	 *
	 * ⚠️ Le contrôle **écrit** au lieu de relire une ligne existante : les groupes de la base portent
	 * déjà la leur, et l'interroger ne dirait rien de ce que `createForStructure()` décide
	 * aujourd'hui. Même procédé que `CommunityFeatureTest::testStartFlagIsOnForCommunities()`.
	 */
	public function testCreationAsksNothing(): void {

		foreach([Structure::EDUCATION, Structure::NETWORK] as $type) {

			$eStructure = Structure::model()
				->select(['id', 'name', 'type', 'communityType'])
				->whereId('IN', StructureSetting::FIXTURE_STRUCTURES)
				->whereType(Structure::COMMUNITY)
				->whereCommunityType($type)
				->whereStatus(Structure::ACTIVE)
				->get();

			if($eStructure->empty()) {
				$this->assertFail('aucun groupe '.$type.' actif dans le décor pour éprouver createForStructure()');
				continue;
			}

			Community::model()->beginTransaction();

				Community::model()->whereStructure($eStructure)->delete();

				CommunityLib::createForStructure($eStructure);

				$eCommunity = Community::model()
					->select(['shareProduction'])
					->whereStructure($eStructure)
					->get();

				$this->assertEquals(0, $eCommunity['shareProduction']->get(), $type.' : la lecture de la production n\'est pas demandée');

			Community::model()->rollBack();

		}

	}

	/**
	 * Une bascule n'écrit que son droit, un public ajouté ou retiré.
	 */
	public function testGrantChange(): void {

		$granted = fn(string $right) => [Community::STAFF];

		$this->assertEquals(['shareProduction' => []], CommunityRightLib::getGrantChange('shareProduction', Community::STAFF, FALSE, $granted), 'une bascule n\'écrit que son droit');
		$this->assertEquals(['shareProduction' => [Community::STAFF, Community::MEMBER]], CommunityRightLib::getGrantChange('shareProduction', Community::MEMBER, TRUE, $granted), 'accorder ajoute le public');

	}

	/**
	 * Rejoindre sans apporter de ferme se propose en formation (décidé le 2026-09-26) et dans un
	 * réseau (décidé le 2026-11-14) : ailleurs, l'invité qui administre une ferme choisit laquelle
	 * il partage.
	 */
	public function testJoinWithoutFarm(): void {

		foreach([Structure::EDUCATION => TRUE, Structure::NETWORK => TRUE, Structure::ACCOUNTING => FALSE] as $type => $expected) {
			$this->assertEquals($expected, $this->getGroup($type)->acceptJoinWithoutFarm(), $type);
		}

		$this->assertFalse(new Structure(['type' => Structure::PRODUCER])->acceptJoinWithoutFarm(), 'une ferme');

	}

	/**
	 * En formation, aucun droit n'est au choix : le démarrage n'a pas d'étape de partage.
	 */
	public function testEducationStartSharesOnlyWhatIsOptional(): void {

		$eStructureEducation = $this->getGroup(Structure::EDUCATION);

		$this->assertEquals(0, CommunityStartUi::getStepNumber($eStructureEducation, 'share'), 'rien à décider, pas d\'étape de partage');
		$this->assertEquals(2, CommunityStartUi::getStepNumber($eStructureEducation, 'invite'), 'les invitations suivent les fonctionnalités, sans étape de présentation');

	}

	/**
	 * Un réseau ne voit l'étape de partage que si Maraîchage, seule fonctionnalité qui lit ses
	 * droits, est allumé (lot MR3 de la mise en route).
	 *
	 * ⚠️ Les éléments portent aussi leur ligne `Feature`, pour la raison écrite en tête du fichier
	 * sur `Community` : `startWith` la lit.
	 */
	public function testNetworkStartSharesOnlyWithVegetable(): void {

		$eStructureNetwork = $this->getGroupWithFeatures(Structure::NETWORK, ['hasCommunityLearning' => TRUE]);

		$this->assertEquals(0, CommunityStartUi::getStepNumber($eStructureNetwork, 'share'), 'réseau aux formations seules : pas d\'étape de partage');
		$this->assertEquals(3, CommunityStartUi::getStepNumber($eStructureNetwork, 'invite'), 'les invitations suivent les fonctionnalités');
		$this->assertTrue(CommunityRightLib::isOptional($eStructureNetwork, 'shareProduction'), 'le paramétrage garde le droit au choix');

		$eStructureNetwork = $this->getGroupWithFeatures(Structure::NETWORK, ['hasQuotation' => TRUE]);

		$this->assertEquals(0, CommunityStartUi::getStepNumber($eStructureNetwork, 'share'), 'les relevés de prix ne ramènent pas l\'étape');

		$eStructureNetwork = $this->getGroupWithFeatures(Structure::NETWORK, ['hasCommunityVegetable' => TRUE]);

		$this->assertEquals(3, CommunityStartUi::getStepNumber($eStructureNetwork, 'share'), 'Maraîchage allumé ramène l\'étape');
		$this->assertEquals(4, CommunityStartUi::getStepNumber($eStructureNetwork, 'invite'), 'les invitations passent en quatrième');

		$eStructureNetwork = $this->getGroupWithFeatures(Structure::NETWORK, []);

		$this->assertEquals(0, CommunityStartUi::getStepNumber($eStructureNetwork, 'share'), 'sans fonctionnalité, pas d\'étape de partage');

	}

	/**
	 * Le paramétrage d'un groupe se range en onglets dès qu'il a un partage à montrer, et ces onglets
	 * tiennent lieu de titre. Une AMAP porte en base les mêmes droits qu'un groupe, que son type ne
	 * lui ouvre pas.
	 */
	public function testSharingSettingsFollowRights(): void {

		foreach([Structure::NETWORK, Structure::EDUCATION] as $type) {

			$eStructure = $this->getGroup($type);

			$this->assertTrue($eStructure->getCommunityAudienceRights() !== [], $type.' : des droits se règlent');
			$this->assertTrue($eStructure->acceptCommunitySharing(), $type.' : le paramétrage a ses onglets');

		}

		$eStructureAmap = $this->getGroup(Structure::NETWORK);
		$eStructureAmap['type'] = Structure::AMAP;

		$this->assertFalse($eStructureAmap->acceptCommunitySharing(), 'une AMAP n\'a pas de partage des données');

	}

	private function getGroupWithFeatures(string $communityType, array $features): Structure {

		// Un id inexistant, pour que les fonctionnalités se posent en mémoire sans rien lire en base
		$eStructure = $this->getGroup($communityType);
		$eStructure['id'] = 99999103;
		$eStructure->conf(Feature::class)->merge($features + array_fill_keys(array_keys(CommunityFeatureLib::FEATURES), FALSE));

		return $eStructure;

	}

}
?>
