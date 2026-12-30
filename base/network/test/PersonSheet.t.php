<?php
namespace network;

/**
 * Les personnes d'un réseau : la liste qu'en lit l'équipe et la fiche de chacune, celle d'un membre
 * (`\structure\MemberUi`) comme celle d'une personne sans compte (`PersonUi`), et les membres tels qu'un producteur les
 * lit, avec de quoi écrire à l'équipe.
 *
 * Décor : celui de `ProducerDecorTest`.
 *
 * Lancement : dev/test package=network file=PersonSheet
 */
class PersonSheetTest extends ProducerDecorTest {

	const PLACE = 'zzTest Saint-Amant';

	/**
	 * Seule une personne qui n'est pas membre porte « Sans compte », que sa fiche soit rattachée à un compte ou non : la
	 * marque ne dit pas à l'équipe qu'une adresse saisie en a un.
	 */
	public function testOnlyMembershipLiftsTheMark(): void {

		$eUserMember = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eUserOutside = $this->createMember('member', new \Collection());

		$ePersonAttached = $this->createPerson('Rattachée', $eUserOutside['email']);
		PersonLib::attachByUser($eUserOutside);
		$ePersonAttached = PersonLib::getByIdForCommunity($this->eStructureNetwork, $ePersonAttached['id']);

		$this->assertTrue($ePersonAttached['user']->is($eUserOutside) and $ePersonAttached->isMember() === FALSE, 'le cas : une fiche rattachée à un compte, sans adhésion');

		$ePersonAlone = $this->createPerson('Seule', NULL);

		$document = $this->getDirectory();
		$eMember = \structure\MemberLib::getByUserAndStructure($eUserMember, $this->eStructureNetwork);

		$isMarked = fn(string $url) => str_contains($this->getRow($document, $url)->textContent, 'Sans compte');

		$this->assertEquals(
			[FALSE, TRUE, TRUE],
			[$isMarked('/structure/member:show?id='.$eMember['id']), $isMarked(PersonUi::url($ePersonAttached)), $isMarked(PersonUi::url($ePersonAlone))],
			'dans la liste, un membre, une fiche rattachée à un compte, une fiche sans compte'
		);

		foreach([$ePersonAttached, $ePersonAlone] as $ePerson) {

			$ePerson = PersonLib::getByIdForCommunity($this->eStructureNetwork, $ePerson['id']);
			$ePerson['invited'] = FALSE;

			$this->assertTrue(str_contains(new PersonUi()->getTitle($ePerson), 'Sans compte'), 'et sur la fiche de '.$ePerson['lastName']);

		}

	}

	/** Le rôle d'un membre et ses sous-groupes se lisent sous son nom, et un réseau sans sous-groupe s'ouvre aussi. */
	public function testSectionsReadUnderTheName(): void {

		$eUser = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eMember = \structure\MemberLib::getByUserAndStructure($eUser, $this->eStructureNetwork);

		$getDetails = fn(\Collection $cSection) => $this->getRow($this->getDirectory($cSection), '/structure/member:show?id='.$eMember['id'])->querySelector('.util-annotation')->textContent;

		$role = $eMember['role']['name'];

		$this->assertEquals($role, $getDetails(new \Collection()), 'sans sous-groupe, le rôle seul');

		$cSection = new \Collection([
			1 => new \structure\Section(['id' => 1, 'name' => 'zzTest Plaine & <b>coteaux</b>', 'users' => [$eUser['id']]]),
			2 => new \structure\Section(['id' => 2, 'name' => 'zzTest Montagne', 'users' => []])
		]);

		$this->assertEquals($role.' · zzTest Plaine & <b>coteaux</b>', $getDetails($cSection), 'puis le seul sous-groupe où il est, écrit tel quel');

	}

	/** La ferme d'une personne porte son lieu, sinon son code postal, dans la liste et sur sa fiche. */
	public function testFarmCarriesItsPlace(): void {

		$this->setPlace(\structure\FixtureLib::F1, self::PLACE);

		$eProducerShared = $this->getProducer(\structure\FixtureLib::F1);
		$eProducerAlone = new Producer(['community' => $this->eStructureNetwork, 'name' => 'zzTest Ferme seule', 'postcode' => '63120']);

		// Hors build() : le test veut ces valeurs exactes, et le formulaire est éprouvé dans ProducerTest.
		ProducerLib::create($eProducerAlone);

		$ePerson = $this->createPerson('Deux fermes', NULL);

		foreach([$eProducerShared, $eProducerAlone] as $eProducer) {
			// Hors build() : le couple vient d'être créé dans ce réseau.
			ProducerPersonLib::create(new ProducerPerson(['person' => $ePerson, 'producer' => $eProducer]));
		}

		$row = $this->getRow($this->getDirectory(), PersonUi::url($ePerson));

		$ePerson = PersonLib::getByIdForCommunity($this->eStructureNetwork, $ePerson['id']);
		PersonLib::fillProducers($this->eStructureNetwork, new \Collection([$ePerson['id'] => $ePerson]));

		$sheet = $this->getDocument($this->under($this->getUser(self::ADVISOR), fn() => PersonUi::getProducersItem($ePerson)))->body;

		foreach(['la liste' => $row, 'la fiche' => $sheet] as $label => $element) {

			$getPlace = fn(Producer $eProducer) => $element->querySelector('a[href="'.ProducerUi::url($eProducer).'"]')?->parentElement->querySelector('.util-annotation')?->textContent;

			$this->assertEquals([self::PLACE, '63120'], [$getPlace($eProducerShared), $getPlace($eProducerAlone)], $label.' dit le lieu de l\'une et le code postal de l\'autre');

		}

	}

	/** Un producteur écrit à l'équipe de son réseau, à l'adresse du réseau. Un autre groupe ne le propose pas. */
	public function testAProducerWritesToTheTeam(): void {

		$data = $this->openCommunity('membres', $this->getUser(self::FARMER));

		$sections = $this->getDocument(new \structure\StructureNetworkUi()->getMembers($data->e, $data->ccMember, $data->cRole))->querySelectorAll('.community-members-section');

		$links = [];

		foreach($sections as $section) {
			$links[] = $section->querySelector('a[href^="mailto:"]')?->getAttribute('href');
		}

		$this->assertTrue(count($links) > 1, 'le cas : l\'équipe et au moins un rôle de membre');
		$this->assertEquals(['mailto:'.$this->eStructureNetwork['legalEmail']] + array_fill(0, count($links), NULL), $links, 'sur l\'équipe seule, l\'adresse du réseau');

		$eStructureEducation = \structure\StructureLib::getById(\structure\FixtureLib::G2);
		$html = new \structure\StructureEducationUi()->getMembers($eStructureEducation, $data->ccMember, $data->cRole);

		$this->assertTrue(str_contains($html, 'community-members-section'), 'le témoin : un centre de formation rend les mêmes sections');
		$this->assertFalse(str_contains($html, 'mailto:'), 'sans ce geste');

	}

	/** « Retirer » reste sur la fiche de qui peut le faire, une seule fois, et sur elle seule. */
	public function testRetireStaysOnTheSheet(): void {

		$eUserAdmin = $this->createMember('admin', new \Collection([$this->eStructureNetwork]));
		$eUserMember = $this->createMember('member', new \Collection([$this->eStructureNetwork]));

		$count = function(\user\User $eUserReader, \user\User $eUserRead): int {

			$eMember = \structure\MemberLib::getByUserAndStructure($eUserRead, $this->eStructureNetwork);

			[, $data] = $this->openPage('structure/member:show', ['id' => (string)$eMember['id']], $eUserReader);

			$html = $this->under($eUserReader, fn() => new \structure\MemberUi()->getUserTitle($data->eMember, $data->eStructure));

			return $this->getDocument($html)->querySelectorAll('a[href="/structure/community:breakMember?id='.$this->eStructureNetwork['id'].'&member='.$eMember['id'].'"]')->length;

		};

		$this->assertEquals(1, $count($eUserAdmin, $eUserMember), 'qui administre retire un membre');
		$this->assertEquals(0, $count($eUserAdmin, $eUserAdmin), 'pas lui-même');
		$this->assertEquals(0, $count($this->getUser(self::ADVISOR), $eUserMember), 'le conseiller n\'en retire aucun');

		$ePerson = $this->createPerson('À retirer', NULL);
		$ePerson = PersonLib::getByIdForCommunity($this->eStructureNetwork, $ePerson['id']);
		$ePerson['invited'] = FALSE;

		$title = $this->under($this->getUser(self::ADVISOR), fn() => new PersonUi()->getTitle($ePerson));

		$this->assertEquals(1, $this->getDocument($title)->querySelectorAll('[data-ajax="/network/person:doUpdateStatus"][post-id="'.$ePerson['id'].'"]')->length, 'et il retire une personne sans compte');

	}

	/** L'adresse d'une fiche ouvre la messagerie, sauf celle d'un membre qui ne la communique pas. */
	public function testAddressOpensTheMailer(): void {

		$eUserAdmin = $this->createMember('admin', new \Collection([$this->eStructureNetwork]));
		$eUserMember = $this->createMember('member', new \Collection([$this->eStructureNetwork]));
		$eMember = \structure\MemberLib::getByUserAndStructure($eUserMember, $this->eStructureNetwork);

		$getAddress = function(string $visibility) use($eUserAdmin, $eUserMember, $eMember): array {

			// Hors build() : le réglage se pose tel que la personne le choisit dans son compte.
			$eUserMember['visibility'] = $visibility;
			\user\UserLib::update($eUserMember, ['visibility']);

			[, $data] = $this->openPage('structure/member:show', ['id' => (string)$eMember['id']], $eUserAdmin);

			$html = $this->under($eUserAdmin, fn() => new \structure\MemberUi()->getUser($data->eStructure, $data->eMember));

			return [$this->getDocument($html)->querySelector('a[href^="mailto:"]')?->getAttribute('href'), str_contains($html, $eUserMember['email'])];

		};

		$this->assertEquals(['mailto:'.$eUserMember['email'], TRUE], $getAddress(\user\User::PUBLIC), 'un membre qui communique son adresse');
		$this->assertEquals([NULL, FALSE], $getAddress(\user\User::PRIVATE), 'un membre qui ne la communique pas');

		foreach(['zztest.network.fiche.'.uniqid().'@example.org', NULL] as $email) {

			$ePerson = $this->createPerson('Adresse', $email);
			$ePerson = PersonLib::getByIdForCommunity($this->eStructureNetwork, $ePerson['id']);
			$ePerson['invited'] = FALSE;
			PersonLib::fillProducers($this->eStructureNetwork, new \Collection([$ePerson['id'] => $ePerson]));

			$html = $this->under($this->getUser(self::ADVISOR), fn() => new PersonUi()->getOne($ePerson));

			$this->assertEquals($email === NULL ? NULL : 'mailto:'.$email, $this->getDocument($html)->querySelector('a[href^="mailto:"]')?->getAttribute('href'), $email === NULL ? 'une personne sans adresse' : 'une personne sans compte');

		}

	}

	private function createPerson(string $lastName, ?string $email): Person {

		$ePerson = new Person([
			'community' => $this->eStructureNetwork,
			'firstName' => 'zzTest',
			'lastName' => $lastName,
			'email' => $email
		]);

		// Hors build() : le test veut ces valeurs exactes, adresse absente comprise.
		PersonLib::create($ePerson);

		return $ePerson;

	}

	/** La liste de l'équipe, lue par le conseiller, avec ces sous-groupes. */
	private function getDirectory(\Collection $cSection = new \Collection()): \Dom\HTMLDocument {

		$html = $this->under($this->getUser(self::ADVISOR), function() use($cSection) {

			[, $data] = $this->openPage('groupe/'.$this->eStructureNetwork['id'].'/membres', ['id' => (string)$this->eStructureNetwork['id']], $this->getUser(self::ADVISOR));

			if($cSection->notEmpty()) {
				\structure\SectionLib::fillSections($data->ccMember, $cSection);
			}

			return new PersonUi()->getDirectory($data->e, $data->ccMember, $data->cPerson, $data->cInvite, $data->cInviteFinished, $cSection, new \structure\Section(), $data->persons, $data->personStatus);

		});

		return $this->getDocument($html);

	}

	private function getRow(\Dom\HTMLDocument $document, string $url): \Dom\Element {
		return $document->querySelector('a.util-button[href="'.$url.'"]')->closest('tr');
	}

	private function getDocument(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
	}

}
?>
