<?php
namespace learning;

/**
 * Ce que l'inscription demande selon qui s'inscrit (`DateEnrollment::getPersonalAsked()`), ce que le
 * compte en remplit déjà (`DateEnrollment::getPersonalKnown()`) et le prix de chaque réponse VIVEA, ce
 * qu'elle écrit d'un champ qu'elle ne demande pas, et le panneau où l'équipe complète et corrige une
 * inscription (`dateEnrollment:doUpdatePersonal`).
 */
class DateEnrollmentPersonalTest extends LearningDateFixtureTest {

	private const VIVEA = ['vivea' => DateEnrollment::FARMER, 'viveaAlready' => '0'];

	/**
	 * Une personne que VIVEA ne finance pas, sur une date gratuite : naissance et sexe ne se demandent
	 * pas, et postés à la main, ils ne s'écrivent ni sur la ligne ni sur le compte. Le téléphone et le
	 * statut sont facultatifs.
	 */
	public function testNotAskedNotWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();
		$eUser = $this->createPerson();

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['phone' => '', 'trainee' => '']), 'sans téléphone ni statut, l\'inscription passe');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

		$this->assertEquals(
			[NULL, NULL, NULL, NULL, NULL],
			[$eDateEnrollment['trainee'], $eDateEnrollment['birthDate'], $eDateEnrollment['sex'], $eDateEnrollment['deliveryCity'], $eDateEnrollment['phone']],
			'naissance, sexe et adresse postés ne s\'écrivent pas'
		);

		$eUserWritten = \user\UserLib::getById($eUser['id']);

		$this->assertEquals([NULL, NULL], [$eUserWritten['birthDate'], $eUserWritten['sex']], 'ni sur le compte');

		// La page publique sans compte, même posés sur la ligne
		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);
		$eStructureCommunity['community'] = \structure\CommunityLib::getByStructure($eStructureCommunity);

		$e = DateEnrollmentLib::getPublicCreateElement($eDate, $eStructureCommunity, new \user\User());
		$e['firstName'] = 'Zztest';
		$e['lastName'] = 'Public';
		$e['email'] = 'zztest.personnel-public@example.org';
		$e['trainee'] = NULL;
		$e['committedAt'] = \Clock::datetime();
		$e['birthDate'] = '1980-05-12';
		$e['sex'] = DateEnrollment::FEMALE;

		$this->writeBefore($eDate, fn() => DateEnrollmentLib::createPublic($e));

		$eDateEnrollmentPublic = $this->getLine($e['id']);

		$this->assertEquals([NULL, NULL], [$eDateEnrollmentPublic['birthDate'], $eDateEnrollmentPublic['sex']], 'la page publique ne les écrit pas non plus');

	}

	/**
	 * Le navigateur exige le téléphone comme le serveur : pour une personne que VIVEA finance ou qui
	 * hésite, pas pour une autre, et la réponse peut changer avant l'envoi. L'astérisque et `required`
	 * vont ensemble, sinon l'écran dit facultatif un champ que l'envoi refuse. Les trois écrans, le
	 * panneau du membre, celui de l'équipe et la page publique, passent par
	 * `LearningDate.changePersonal()`, joué ici dans node sur un formulaire réduit à ses champs. La
	 * naissance et le sexe que le compte remplit se lisent dans son résumé quand ils se demandent.
	 */
	public function testPhoneRequiredInBrowser(): void {

		$cases = [
			'finançable' => [[DateEnrollment::FARMER], TRUE],
			'qui hésite' => [['unsure'], TRUE],
			'non finançable' => [[DateEnrollment::PUBLIC], FALSE],
			'date sans question VIVEA' => [[NULL], FALSE],
			'non finançable, puis finançable' => [[DateEnrollment::PUBLIC, DateEnrollment::FARMER], TRUE],
			'finançable, puis non finançable' => [[DateEnrollment::FARMER, DateEnrollment::PUBLIC], FALSE],
		];

		$script = '
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/learning.js').', "utf8");
			const context = vm.createContext({
				ResizeObserver: class { observe() {} unobserve() {} },
				document: {addEventListener() {}}
			});
			vm.runInContext(source + ";globalThis.LearningDate = LearningDate;", context);

			const play = (answers, community) => {

				const node = () => ({hidden: false, disabled: false, checked: false, classList: {}, qsa() {}, closest: () => node()});
				const build = () => {
					const element = node();
					element.classList.toggle = (name, state) => element.hidden = state;
					element.closest = () => build();
					return element;
				};

				const asterisk = build();
				const known = build();
				const inputs = {none: build(), other: build()};

				let vivea = null;

				const form = {
					querySelector(selector) {
						if(selector === "[data-personal-paid]") {
							return phone;
						}
						if(selector.startsWith("[name=\"vivea\"]")) {
							return (vivea === null) ? null : {value: vivea};
						}
						if(selector.startsWith("[data-trainee=")) {
							return inputs[selector.includes("none") ? "none" : "other"];
						}
						if(selector.startsWith("[name=\"trainee\"]")) {
							return null;
						}
						return selector.startsWith("[data-wrapper=\"phone\"]") ? asterisk : build();
					},
					qsa(selector, callback) {
						callback(known);
					}
				};

				// Le champ tel que le serveur le rend, `required` posé par `phone*`.
				const phone = {required: true, dataset: {personalPaid: "0", personalCommunity: community, personalOnline: "0"}, closest: () => form};

				answers.forEach(answer => {
					vivea = answer;
					context.LearningDate.changePersonal(phone);
				});

				return [phone.required, asterisk.hidden === false, known.hidden === false];

			};

			const result = {};

			Object.entries('.json_encode(array_map(fn(array $case) => $case[0], $cases)).').forEach(([name, answers]) => {
				result[name] = {member: play(answers, "0"), community: play(answers, "1")};
			});

			process.stdout.write(JSON.stringify(result));
		';

		$browser = $this->evalNode($script) ?? [];

		foreach($cases as $name => [, $required]) {
			$this->assertEquals([$required, $required, $required], $browser[$name]['member'] ?? NULL, $name.', la personne s\'inscrit : exigé, marqué d\'un astérisque, sa naissance et son sexe dans le résumé');
			$this->assertEquals([$required, $required, $required], $browser[$name]['community'] ?? NULL, $name.', l\'équipe l\'ajoute');
		}

	}

	/**
	 * Sur une date que VIVEA finance, une personne finançable donne tout, statut compris, sans « Aucun
	 * de ces statuts » ; non finançable, elle s'inscrit sans eux.
	 */
	public function testFinanced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		foreach(['phone', 'birthDate', 'sex'] as $property) {
			$result = $this->enroll($this->createPerson(), $eDate, [$property => ''] + self::VIVEA);
			$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'DateEnrollment::'.$property.'.required'), $property.' exigé ('.$result[1].')');
		}

		$result = $this->enroll($this->createPerson(), $eDate, ['trainee' => ''] + self::VIVEA);
		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'DateEnrollment::trainee.chosen'), 'pas de statut vide pour une personne finançable ('.$result[1].')');

		$result = $this->enroll($this->createPerson(), $eDate, ['deliveryCity' => ''] + self::VIVEA);
		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'DateEnrollment::deliveryAddress.empty'), 'adresse sans ville refusée ('.$result[1].')');

		$eUser = $this->createPerson();
		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['phone' => '', 'birthDate' => '', 'sex' => '', 'trainee' => '', 'vivea' => DateEnrollment::PUBLIC]), 'non finançable, l\'inscription passe sans eux');

	}

	/**
	 * À sa deuxième inscription, une personne retrouve dans le résumé de son compte ce que la première
	 * y a laissé, et l'envoi du formulaire tel qu'il s'affiche l'écrit sur la nouvelle ligne.
	 */
	public function testKnownAsRendered(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		$eDateNext = $this->createDate($eCourse, 20);
		$eUser = $this->createPerson();

		$this->assertEquals([[], ['phone', 'trainee', 'birthDate', 'sex']], $this->getPersonalPlaces($this->getForm($eUser, $eDateNext)), 'un compte vide ne range rien, tout se demande');

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, self::VIVEA), 'décor : une première inscription');

		$document = $this->getForm($eUser, $eDateNext);

		$this->assertEquals([['phone', 'trainee', 'birthDate', 'sex'], []], $this->getPersonalPlaces($document), 'ce que le compte remplit est dans son résumé, une seule fois');

		// Le compte du décor n'a pas de pays et ne garde donc pas l'adresse (`updateUser()`), que la
		// personne écrit à nouveau.
		$address = array_filter(self::PERSONAL, fn(string $property) => str_starts_with($property, 'delivery'), ARRAY_FILTER_USE_KEY);

		$this->actAs($eUser);
		$result = $this->executePage('learning/dateEnrollment:doCreate', self::VIVEA + ['commitment' => ['presence', 'cancel', 'conditions']] + $address + $this->getInputs($document));
		$this->actAs($this->eUserAdmin);

		$this->assertEquals([\ReloadAction::class, NULL], $result, 'envoyé sans ouvrir le résumé, le formulaire est accepté');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDateNext, $eUser);

		$this->assertEquals(
			['0600000000', DateEnrollment::FARMER, '1980-05-12', DateEnrollment::FEMALE],
			[$eDateEnrollment['phone'], $eDateEnrollment['trainee'], $eDateEnrollment['birthDate'], $eDateEnrollment['sex']],
			'la nouvelle ligne porte ce que le résumé montrait'
		);

	}

	/**
	 * Un compte qui n'a ni naissance ni sexe : ils se demandent dans le formulaire, à côté du résumé qui
	 * porte le téléphone et le statut.
	 */
	public function testKnownPartial(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		$eDateNext = $this->createDate($eCourse, 20);
		$eUser = $this->createPerson();

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['vivea' => DateEnrollment::PUBLIC]), 'décor : une première inscription que VIVEA ne finance pas');

		$this->assertEquals([['phone', 'trainee'], ['birthDate', 'sex']], $this->getPersonalPlaces($this->getForm($eUser, $eDateNext)));

	}

	/**
	 * Chaque réponse VIVEA porte le prix qu'elle fait payer, et « Je ne sais pas » celui d'un refus.
	 * Rien sur une date que personne ne paie, ni sur une date qui a un prix abonné, dont le prix suit aussi
	 * la structure et se lit sous les réponses.
	 */
	public function testViveaPrices(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		$eUser = $this->createPerson();

		$setPrice = fn(string $priceFunded, string $price, array $input = []) => $this->assertEquals([\ReloadAction::class, NULL], $this->postParameters($input + [
			'id' => (string)$eCourse['id'],
			'priceFunded' => $priceFunded,
			'price' => $price,
			'funding' => [Course::VIVEA],
			'fundingNote' => ''
		]), 'décor : les prix de la formation');

		$setPrice('25', '70');

		$this->assertEquals([
			DateEnrollment::FARMER => ['25,00 €', NULL],
			DateEnrollment::PUBLIC => ['70,00 €', NULL],
			DateEnrollment::VIVEA_UNSURE => ['25,00 €', '70,00 € si vous n\'êtes pas finançable'],
		], $this->getViveaPrices($this->getForm($eUser, $eDate)), 'un prix par réponse');

		$setPrice('0', '70');

		$this->assertEquals([
			DateEnrollment::FARMER => ['Financé', 'Sous réserve d\'éligibilité'],
			DateEnrollment::PUBLIC => ['70,00 €', NULL],
			DateEnrollment::VIVEA_UNSURE => ['Financé', '70,00 € si vous n\'êtes pas finançable'],
		], $this->getViveaPrices($this->getForm($eUser, $eDate)), 'une place financée en entier');

		$setPrice('0', '0');

		$this->assertEquals([
			DateEnrollment::FARMER => [NULL, NULL],
			DateEnrollment::PUBLIC => [NULL, NULL],
			DateEnrollment::VIVEA_UNSURE => [NULL, NULL],
		], $this->getViveaPrices($this->getForm($eUser, $eDate)), 'une date gratuite');

		$structureSubscriptionInitial = LearningSetting::$structureSubscription;

		// Le réseau du décor tient le rôle du réseau de Ouvretaferme, le seul dont les formations ont un prix abonné.
		LearningSetting::$structureSubscription = self::COMMUNITY_NETWORK;

		try {

			$setPrice('25', '70', ['paid' => '1', 'priceSubscribed' => '30']);

			$document = $this->getForm($eUser, $eDate);

			// Sans le package des abonnements, le prix abonné posté s'ignore : chaque réponse garde le sien
			if(\structure\StructureSetting::hasSubscriptionPackage() === FALSE) {

				$this->assertEquals(0, $document->querySelectorAll('[data-subscription-price]')->length, 'aucun prix abonné');
				$this->assertEquals([
					DateEnrollment::FARMER => ['25,00 €', NULL],
					DateEnrollment::PUBLIC => ['70,00 €', NULL],
					DateEnrollment::VIVEA_UNSURE => ['25,00 €', '70,00 € si vous n\'êtes pas finançable'],
				], $this->getViveaPrices($document), 'un prix par réponse');

			} else {

				$this->assertEquals(1, $document->querySelectorAll('[data-subscription-price="farmer"]')->length, 'décor : le prix se lit sous les réponses');
				$this->assertEquals([
					DateEnrollment::FARMER => [NULL, NULL],
					DateEnrollment::PUBLIC => [NULL, NULL],
					DateEnrollment::VIVEA_UNSURE => [NULL, NULL],
				], $this->getViveaPrices($document), 'un prix qui suit aussi la structure ne se lit pas sur la réponse');

			}

		} finally {
			LearningSetting::$structureSubscription = $structureSubscriptionInitial;
		}

	}

	/**
	 * Une place qui se paie : le statut est exigé, « Aucun de ces statuts » compris, et l'adresse d'un
	 * chef d'exploitation ou d'un cotisant solidaire, que la facture porte.
	 */
	public function testPriced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->setPrice($eCourse, '50');

		$eDate = DateLib::getById($eDate['id']);
		$this->assertTrue(DateEnrollmentLib::getCreateElement($eDate, $this->createPerson())->isPriced(), 'décor : la date se paie');

		$result = $this->enroll($this->createPerson(), $eDate, ['trainee' => NULL]);
		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'DateEnrollment::trainee.chosen'), 'aucun statut choisi, refusé ('.$result[1].')');

		$result = $this->enroll($this->createPerson(), $eDate, ['deliveryStreet1' => '', 'deliveryPostcode' => '', 'deliveryCity' => '']);
		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'DateEnrollment::deliveryAddress.empty'), 'chef d\'exploitation sans adresse, refusé ('.$result[1].')');

		$eUser = $this->createPerson();
		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['trainee' => '', 'deliveryStreet1' => '', 'deliveryPostcode' => '', 'deliveryCity' => '']), '« Aucun de ces statuts » sans adresse, accepté');
		$this->assertEquals(NULL, DateEnrollmentLib::getByDateAndUser($eDate, $eUser)['trainee'], 'statut vide');

		$eUser = $this->createPerson();
		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['trainee' => DateEnrollment::EMPLOYEE]), 'salarié, accepté');
		$this->assertEquals(NULL, DateEnrollmentLib::getByDateAndUser($eDate, $eUser)['deliveryCity'], 'son adresse ne se demande pas et ne s\'écrit pas');

	}

	/**
	 * L'équipe ajoute une personne non finançable sans statut ni adresse, et une adresse partielle se
	 * refuse.
	 */
	public function testByCommunity(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();

		\user\ThrottleLib::clear('learning-community-mail', $this->eStructureNetwork['id']);

		$input = [
			'date' => (string)$eDate['id'],
			'firstName' => 'Zztest',
			'lastName' => 'Personnel',
			'email' => 'zztest.personnel-ajout@example.org',
			'structureName' => '',
			'trainee' => '',
			'phone' => '',
			'deliveryStreet1' => '',
			'deliveryStreet2' => 'zzTest bâtiment B',
			'deliveryPostcode' => '',
			'deliveryCity' => '',
		];

		$result = $this->executePage('learning/dateEnrollment:doCreateByCommunity', $input);
		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'DateEnrollment::deliveryAddress.incomplete'), 'un complément d\'adresse seul, refusé ('.$result[1].')');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/dateEnrollment:doCreateByCommunity', ['deliveryStreet2' => '', 'birthDate' => '1980-05-12', 'sex' => DateEnrollment::MALE] + $input), 'sans statut ni adresse, l\'ajout passe');

		$eDateEnrollment = DateEnrollment::model()
			->select(DateEnrollment::getSelection())
			->whereDate($eDate)
			->whereEmail($input['email'])
			->get();

		$this->assertEquals([NULL, NULL], [$eDateEnrollment['birthDate'], $eDateEnrollment['sex']], 'naissance et sexe postés par l\'équipe ne s\'écrivent pas');

	}

	/**
	 * Une personne financée à qui il manque des informations : la fiche les compte, le panneau les
	 * écrit, partiellement s'il le faut, et ne vide pas ce qui est rempli. Un champ que l'envoi ne porte
	 * pas garde sa valeur, et ce qui n'est pas dans la liste du panneau ne s'écrit pas. Le compte ne
	 * reçoit rien.
	 */
	public function testUpdateFinanced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$eUser = $this->createPerson();

		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$this->fundByVivea($eCourse);
		$this->updateVivea($eDateEnrollment);

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertTrue($eDateEnrollment->isViveaFarmer(), 'décor : passée en finançable');
		$this->assertEquals(['phone', 'birthDate', 'sex', 'deliveryAddress'], $eDateEnrollment->getPersonalMissing(), 'il manque quatre informations, le statut est donné');
		$this->assertEquals(['phone', 'trainee', 'birthDate', 'sex', 'deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity', 'deliveryAddress'], $eDateEnrollment->getPropertiesPersonalByCommunity(), 'les champs du panneau');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['phone' => '0611111111']), 'enregistré incomplet');

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertEquals(['0611111111', DateEnrollment::FARMER], [$eDateEnrollment['phone'], $eDateEnrollment['trainee']], 'le téléphone s\'écrit, le statut non posté reste');
		$this->assertEquals(3, count($eDateEnrollment->getPersonalMissing()), 'il en manque trois');

		$this->assertEquals([\FailAction::class, 'DateEnrollment::phone.kept'], $this->update($eDateEnrollment, ['phone' => '']), 'un téléphone rempli ne se vide pas');
		$this->assertEquals([\FailAction::class, 'DateEnrollment::trainee.kept'], $this->update($eDateEnrollment, ['trainee' => '']), 'ni le statut');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, [
			'birthDate' => '1980-05-12',
			'sex' => DateEnrollment::MALE,
			'deliveryStreet1' => '1 rue des Essais',
			'deliveryStreet2' => '',
			'deliveryPostcode' => '63000',
			'deliveryCity' => 'Clermont-Ferrand',
			'vivea' => DateEnrollment::PUBLIC,
			'email' => 'zztest.autre@example.org',
			'firstName' => 'Autre',
			'status' => DateEnrollment::CANCELED,
			'price' => '12',
		]), 'complétée');

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertEquals([], $eDateEnrollment->getPersonalMissing(), 'plus rien ne manque');
		$this->assertEquals(
			[DateEnrollment::FARMER, DateEnrollment::CONFIRMED, NULL, NULL],
			[$eDateEnrollment['vivea'], $eDateEnrollment['status'], $eDateEnrollment['email'], $eDateEnrollment['firstName']],
			'ce qui n\'est pas dans la liste du panneau ne s\'écrit pas'
		);

		$eUserWritten = \user\UserLib::getById($eUser['id']);
		$this->assertEquals([NULL, NULL, NULL], [$eUserWritten['phone'], $eUserWritten['birthDate'], $eUserWritten['deliveryCity']], 'le compte ne reçoit rien');

		$this->assertEquals([\FailAction::class, 'DateEnrollment::deliveryAddress.kept'], $this->update($eDateEnrollment, ['deliveryStreet1' => '', 'deliveryPostcode' => '', 'deliveryCity' => '']), 'l\'adresse ne se vide pas');
		$this->assertEquals([\FailAction::class, 'DateEnrollment::deliveryAddress.kept'], $this->update($eDateEnrollment, ['deliveryStreet1' => '', 'deliveryPostcode' => '']), 'ni en partie, la ville non postée');
		$this->assertEquals(['1 rue des Essais', '63000', 'Clermont-Ferrand'], [$this->getLine($eDateEnrollment['id'])['deliveryStreet1'], $this->getLine($eDateEnrollment['id'])['deliveryPostcode'], $this->getLine($eDateEnrollment['id'])['deliveryCity']], 'l\'adresse reste entière');
		$this->assertEquals([\FailAction::class, 'DateEnrollment::deliveryAddress.incomplete'], $this->update($eDateEnrollment, ['deliveryStreet1' => '1 rue des Essais', 'deliveryPostcode' => '63000', 'deliveryCity' => '']), 'une adresse sans ville, refusée');

	}

	/**
	 * Une personne non financée : téléphone, statut et adresse se vident, l'adresse en bloc, ville
	 * comprise, même quand une partie seulement est postée ; naissance et sexe vides ne sont pas dans
	 * le panneau, et postés ne s'écrivent pas.
	 */
	public function testUpdateNotFinanced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();
		$eDateEnrollment = $this->getPrepared($this->enrollConfirmed($eDate, $this->createPerson()));

		$this->assertEquals(['phone', 'trainee', 'deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity', 'deliveryAddress'], $eDateEnrollment->getPropertiesPersonalByCommunity(), 'naissance et sexe vides, hors du panneau');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, [
			'phone' => '0622222222',
			'birthDate' => '1980-05-12',
			'sex' => DateEnrollment::FEMALE,
			'deliveryStreet1' => '1 rue des Essais',
			'deliveryStreet2' => '',
			'deliveryPostcode' => '63000',
			'deliveryCity' => 'Clermont-Ferrand',
		]), 'complétée');

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertEquals(['0622222222', 'Clermont-Ferrand', NULL, NULL], [$eDateEnrollment['phone'], $eDateEnrollment['deliveryCity'], $eDateEnrollment['birthDate'], $eDateEnrollment['sex']], 'naissance et sexe postés ne s\'écrivent pas');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['deliveryStreet1' => '', 'deliveryPostcode' => '']), 'une partie de l\'adresse postée vide');

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertEquals([NULL, NULL, NULL], [$eDateEnrollment['deliveryStreet1'], $eDateEnrollment['deliveryPostcode'], $eDateEnrollment['deliveryCity']], 'l\'adresse se vide en bloc, jamais en partie');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['phone' => '', 'trainee' => '', 'deliveryStreet1' => '', 'deliveryPostcode' => '', 'deliveryCity' => '']), 'tout se vide');

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertEquals([NULL, NULL, NULL], [$eDateEnrollment['phone'], $eDateEnrollment['trainee'], $eDateEnrollment['deliveryCity']], 'vidés');

	}

	/**
	 * Un panneau ouvert avant l'enregistrement d'un collègue n'écrit rien, ni sur une inscription
	 * annulée depuis. La personne elle-même et une inscription annulée n'ouvrent pas le panneau.
	 */
	public function testUpdateRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();
		$eUser = $this->createPerson();
		$eDateEnrollment = $this->getPrepared($this->enrollConfirmed($eDate, $eUser));

		$fingerprint = $eDateEnrollment->getPersonalFingerprint();

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['phone' => '0633333333']), 'le premier panneau enregistre');
		$this->assertEquals([\FailAction::class, 'DateEnrollment::changed'], $this->update($eDateEnrollment, ['phone' => '0644444444'], $fingerprint), 'le second, ouvert avant, est refusé');
		$this->assertEquals('0633333333', $this->getLine($eDateEnrollment['id'])['phone'], 'la première saisie reste');

		$this->actAs($eUser);
		$this->assertTrue(is_string($this->executeView('learning/dateEnrollment:updatePersonal', ['id' => (string)$eDateEnrollment['id']])), 'la personne elle-même n\'ouvre pas le panneau');
		$this->actAs($this->eUserAdmin);

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);
		$fingerprint = $eDateEnrollment->getPersonalFingerprint();

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment['id']), DateEnrollment::COMMUNITY);

		$this->assertEquals([\FailAction::class, 'DateEnrollment::changed'], $this->update($eDateEnrollment, ['phone' => '0655555555'], $fingerprint), 'annulée, la route refuse et le dit');

		// Annulée entre l'ouverture du panneau et l'écriture : la ligne relue sous verrou le dit.
		$eDateEnrollment['phone'] = '0655555555';

		$fw = new \FailWatch();
		DateEnrollmentLib::updatePersonal($eDateEnrollment, ['phone'], $fingerprint);
		$this->assertEquals(['DateEnrollment::changed'], array_column($this->getFails($fw), 0), 'annulée entre-temps, rien d\'écrit');
		unset($fw);

		$this->assertEquals('0633333333', $this->getLine($eDateEnrollment['id'])['phone'], 'la ligne garde son téléphone');
		$this->assertTrue(is_string($this->executeView('learning/dateEnrollment:updatePersonal', ['id' => (string)$eDateEnrollment['id']])), 'une inscription annulée n\'ouvre pas le panneau');

	}

	/**
	 * La formation supprimée pendant que l'équipe corrige une inscription emporte la ligne : les coordonnées,
	 * le statut VIVEA et le prix sont refusés par le message d'une inscription changée, sans rien écrire.
	 */
	public function testLineGone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();

		foreach([
			'coordonnées' => fn(DateEnrollment $e, string $fingerprint) => DateEnrollmentLib::updatePersonal($e, ['phone'], $fingerprint),
			'statut VIVEA' => fn(DateEnrollment $e) => DateEnrollmentLib::updateVivea($e, ['viveaBlock']),
			'prix' => fn(DateEnrollment $e) => DateEnrollmentLib::updatePrice($e),
		] as $case => $update) {

			$eDateEnrollment = $this->getPrepared($this->enrollConfirmed($eDate, $this->createPerson()));
			$fingerprint = $eDateEnrollment->getPersonalFingerprint();
			$eDateEnrollment['phone'] = '0655555555';
			$eDateEnrollment['price'] = NULL;

			$states = \ModuleModel::getTransactionStates();

			$fw = new \FailWatch();
			$update($eDateEnrollment, $fingerprint);
			$this->assertEquals([], $this->getFails($fw), $case.' : accepté tant que la ligne existe');
			unset($fw);

			// Hors du Lib, que rien n'appelle seul sur une ligne : elle part avec sa formation.
			DateEnrollment::model()->delete($eDateEnrollment);

			$warnings = [];
			set_error_handler(function(int $code, string $message) use(&$warnings): bool {
				$warnings[] = $message;
				return TRUE;
			});

			$fw = new \FailWatch();

			try {
				$update($eDateEnrollment, $fingerprint);
			} finally {
				restore_error_handler();
			}

			$this->assertEquals(['DateEnrollment::changed'], array_column($this->getFails($fw), 0), $case.' : refusé quand elle a disparu');
			$this->assertEquals([], $warnings, $case.' : la ligne disparue ne se lit pas');
			unset($fw);

			$this->assertEquals($states, \ModuleModel::getTransactionStates(), $case.' : la pile de transactions rendue');

		}

	}

	/**
	 * Une formation en ligne gratuite, sans question ni VIVEA, s'inscrit en un clic, sans champ
	 * personnel ; payante, elle ouvre le panneau, et demande le téléphone et l'adresse, jamais la
	 * naissance ni le sexe.
	 */
	public function testOnline(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->seed();

		$eCourse = $this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE);
		$eCourse['offer'] = Course::NETWORK;
		CourseLib::update($eCourse, ['offer']);

		$eUser = $this->createPerson();

		$eCourse = CourseLib::getById($eCourse['id']);
		$eCourse['onlineConfirm'] = EnrollmentLib::getOnlineConfirm($eCourse);

		$this->actAs($eUser);
		EnrollmentLib::fillPanel($eCourse, $eUser);
		$this->actAs($this->eUserAdmin);

		$this->assertFalse($eCourse->hasEnrollmentPanel(), 'gratuite et sans question, un clic');

		$this->setPrice($eCourse, '30');

		$eCourse = CourseLib::getById($eCourse['id']);
		$eCourse['onlineConfirm'] = EnrollmentLib::getOnlineConfirm($eCourse);

		$this->actAs($eUser);
		EnrollmentLib::fillPanel($eCourse, $eUser);

		$e = new Enrollment(['user' => $eUser, 'course' => $eCourse]);
		EnrollmentLib::preparePersonal($e);

		$this->actAs($this->eUserAdmin);

		$this->assertTrue($eCourse->hasEnrollmentPanel(), 'payante, le panneau');
		$this->assertEquals(['phone' => TRUE, 'deliveryAddress' => TRUE], $e->getPersonalAsked(), 'téléphone et adresse, ni naissance ni sexe');

	}

	/**
	 * Naissance et sexe d'une personne non financée, remplis : le panneau les montre, l'équipe les
	 * corrige puis les vide. Un autre membre que l'équipe n'ouvre pas le panneau.
	 */
	public function testUpdateBirthNotFinanced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		// Hors de build() : une inscription d'avant le lot, ou passée en non finançable, porte ces valeurs.
		DateEnrollment::model()->update($eDateEnrollment, ['birthDate' => '1980-05-12', 'sex' => DateEnrollment::FEMALE]);

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		$this->assertTrue(in_array('birthDate', $eDateEnrollment->getPropertiesPersonalByCommunity(), TRUE) and in_array('sex', $eDateEnrollment->getPropertiesPersonalByCommunity(), TRUE), 'remplis, ils sont dans le panneau');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['birthDate' => '1981-06-13', 'sex' => DateEnrollment::MALE]), 'corrigés');
		$this->assertEquals(['1981-06-13', DateEnrollment::MALE], [$this->getLine($eDateEnrollment['id'])['birthDate'], $this->getLine($eDateEnrollment['id'])['sex']], 'les corrections s\'écrivent');

		$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['birthDate' => '', 'sex' => '']), 'vidés');
		$this->assertEquals([NULL, NULL], [$this->getLine($eDateEnrollment['id'])['birthDate'], $this->getLine($eDateEnrollment['id'])['sex']], 'vides');

		$this->actAs($this->createPerson());
		$this->assertTrue(is_string($this->executeView('learning/dateEnrollment:updatePersonal', ['id' => (string)$eDateEnrollment['id']])), 'un autre membre n\'ouvre pas le panneau');
		$this->actAs($this->eUserAdmin);

	}

	/**
	 * Une formation en ligne : gratuite, un clic inscrit sans rien écrire des champs personnels, même
	 * postés. Payante, `enrollment:doCreate` sans téléphone ni adresse se refuse, et passe sans
	 * naissance ni sexe, qui ne s'écrivent pas. Un compte qui a un prénom le garde.
	 */
	public function testOnlineWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->seed();

		$eCourse = $this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE);
		$eCourse['offer'] = Course::NETWORK;
		CourseLib::update($eCourse, ['offer']);
		$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzTest leçon', 10);

		$eUser = $this->createPerson();

		$this->actAs($eUser);
		$result = $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => '', 'fundingRequested' => '0', 'firstName' => 'Autre'] + self::PERSONAL);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(in_array($result[0], [\RedirectAction::class, \ReloadAction::class], TRUE), 'gratuite, un clic inscrit ('.$result[0].')');

		$eEnrollment = Enrollment::model()->select(Enrollment::model()->getProperties())->whereUser($eUser)->whereCourse($eCourse)->get();

		$this->assertEquals(
			[NULL, NULL, NULL, NULL, NULL, NULL, NULL],
			[$eEnrollment['phone'], $eEnrollment['birthDate'], $eEnrollment['sex'], $eEnrollment['deliveryStreet1'], $eEnrollment['deliveryStreet2'], $eEnrollment['deliveryPostcode'], $eEnrollment['deliveryCity']],
			'aucun champ personnel ne s\'écrit'
		);
		$this->assertEquals($eUser['firstName'], \user\UserLib::getById($eUser['id'])['firstName'], 'le prénom du compte ne change pas');

		$this->setPrice($eCourse, '30');

		$eUserPaying = $this->createPerson();

		$this->actAs($eUserPaying);
		$result = $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => '', 'fundingRequested' => '0', 'phone' => '', 'deliveryCity' => ''] + self::PERSONAL);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'Enrollment::phone.required') and str_contains($result[1], 'Enrollment::deliveryAddress.empty'), 'payante, téléphone et adresse exigés ('.$result[1].')');

		$this->actAs($eUserPaying);
		$result = $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => '', 'fundingRequested' => '0', 'birthDate' => '', 'sex' => ''] + self::PERSONAL);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(in_array($result[0], [\RedirectAction::class, \ReloadAction::class], TRUE), 'sans naissance ni sexe, elle passe ('.($result[1] ?? $result[0]).')');

		$eEnrollment = Enrollment::model()->select(Enrollment::model()->getProperties())->whereUser($eUserPaying)->whereCourse($eCourse)->get();

		$this->assertEquals([self::PERSONAL['phone'], self::PERSONAL['deliveryCity'], NULL, NULL], [$eEnrollment['phone'], $eEnrollment['deliveryCity'], $eEnrollment['birthDate'], $eEnrollment['sex']], 'téléphone et adresse écrits, ni naissance ni sexe');

		// Ce que le panneau demande se refuse aussi posté sans lui, une condition à la fois.
		$this->setPrice($eCourse, '0');

		$eUserNoName = $this->createPerson();

		// Hors build() : un compte sans prénom, que le formulaire du compte admet sur un compte privé.
		\user\User::model()->update($eUserNoName, ['firstName' => NULL]);

		$this->actAs($eUserNoName);
		$result = $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => '', 'fundingRequested' => '0', 'firstName' => '']);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'Enrollment::firstName.account'), 'prénom vide d\'un compte qui n\'en a pas, refusé ('.($result[1] ?? $result[0]).')');

		$this->fundByVivea($eCourse);

		$eUserVivea = $this->createPerson();

		$this->actAs($eUserVivea);
		$result = $this->executePage('learning/enrollment:doCreate', ['course' => (string)$eCourse['id'], 'structure' => '', 'fundingRequested' => '0']);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue($result[0] === \FailAction::class and str_contains($result[1], 'Enrollment::vivea'), 'sans réponse à la question VIVEA, refusé ('.($result[1] ?? $result[0]).')');
		$this->assertTrue(Enrollment::model()->whereUser($eUserVivea)->whereCourse($eCourse)->exists() === FALSE, 'aucune ligne');

	}

	/**
	 * Un compte sans adresse, membre d'une structure qui en a une : l'adresse du siège, laissée telle
	 * quelle, reste sur l'inscription et ne va pas sur le compte, même quand « Au nom de » ne coche plus
	 * cette structure. Modifiée, elle va sur le compte.
	 */
	public function testStructureAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		$eStructure = $this->getFarm();

		// Hors build() : le décor veut ce siège précis, que le formulaire de la structure poserait aussi.
		\structure\Structure::model()->update($eStructure, [
			'legalStreet1' => '2 chemin du Siège',
			'legalStreet2' => NULL,
			'legalPostcode' => '26400',
			'legalCity' => 'Crest',
		]);

		$address = ['deliveryStreet1' => '2 chemin du Siège', 'deliveryStreet2' => '', 'deliveryPostcode' => '26400', 'deliveryCity' => 'Crest'];

		$eUser = $this->createPerson();
		$this->join($eUser, $eStructure);

		// Hors build() : un compte qui a un pays et pas d'adresse, ce que `updateUser()` complète.
		\user\User::model()->update($eUser, ['deliveryCountry' => \user\CountryLib::getByCode('FR')]);

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['structure' => ''] + $address + self::VIVEA), 'inscrite à titre personnel, l\'adresse du siège laissée telle quelle');

		$eDateEnrollment = DateEnrollment::model()->select(DateEnrollment::getSelection())->whereDate($eDate)->whereUser($eUser)->get();

		$this->assertEquals('Crest', $eDateEnrollment['deliveryCity'], 'l\'adresse reste sur l\'inscription');
		$this->assertEquals(NULL, \user\UserLib::getById($eUser['id'])['deliveryCity'], 'elle ne va pas sur le compte');

		$eDateOther = $this->createDate($eCourse, 11);

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDateOther, ['structure' => ''] + ['deliveryStreet1' => '4 chemin du Siège'] + $address + self::VIVEA), 'adresse modifiée');
		$this->assertEquals('4 chemin du Siège', \user\UserLib::getById($eUser['id'])['deliveryStreet1'], 'modifiée, elle va sur le compte');

	}

	/**
	 * La fiche client d'une autre structure, qui suit l'adresse du compte (`selling\UserObserverLib`),
	 * garde la sienne quand l'adresse du siège, laissée telle quelle, ne va pas sur le compte. Modifiée,
	 * l'adresse va sur le compte, et de là sur la fiche.
	 */
	public function testStructureAddressCustomer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		$eStructure = $this->getFarm();

		// Hors build() : le décor veut ce siège précis, que le formulaire de la structure poserait aussi.
		\structure\Structure::model()->update($eStructure, [
			'legalStreet1' => '2 chemin du Siège',
			'legalStreet2' => NULL,
			'legalPostcode' => '26400',
			'legalCity' => 'Crest',
		]);

		$address = ['deliveryStreet1' => '2 chemin du Siège', 'deliveryStreet2' => '', 'deliveryPostcode' => '26400', 'deliveryCity' => 'Crest'];

		$eUser = $this->createPerson();
		$this->join($eUser, $eStructure);

		// Hors build() : un compte qui a un pays et pas d'adresse, ce que `updateUser()` complète.
		\user\User::model()->update($eUser, ['deliveryCountry' => \user\CountryLib::getByCode('FR')]);

		$eStructureCustomer = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		if($this->assertDecorPresent($eStructureCustomer->notEmpty(), 'la ferme '.\structure\FixtureLib::F1.' du décor commun') === FALSE) {
			return;
		}

		$eCustomer = new \selling\Customer([
			'structure' => $eStructureCustomer,
			'user' => new \user\User()
		]);

		$fw = new \FailWatch();

		// Le formulaire « Nouveau client », construit comme son doCreate (forme de structure/test/InviteApi).
		$eCustomer->build(['category', 'firstName', 'lastName', 'email', 'deliveryCountry', 'invoiceCountry'], [
			'category' => \selling\Customer::PRIVATE,
			'firstName' => 'zzTest',
			'lastName' => 'Client G200',
			'email' => '',
			'deliveryCountry' => $eStructureCustomer['legalCountry']['id'],
			'invoiceCountry' => $eStructureCustomer['legalCountry']['id']
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('client refusé : '.json_encode($fw->get())));

		// Hors build() : la fiche liée au compte et son adresse de livraison, que la structure a saisies.
		$eCustomer->merge([
			'user' => $eUser,
			'deliveryStreet1' => '9 rue du Client',
			'deliveryStreet2' => NULL,
			'deliveryPostcode' => '69001',
			'deliveryCity' => 'Lyon',
		]);

		\selling\CustomerLib::create($eCustomer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDate, ['structure' => ''] + $address + self::VIVEA), 'inscrite à titre personnel, l\'adresse du siège laissée telle quelle');

		$this->assertEquals(['9 rue du Client', 'Lyon'], $this->getCustomerAddress($eCustomer), 'la fiche client de l\'autre structure garde son adresse');

		$eDateOther = $this->createDate($eCourse, 11);

		$this->assertEquals([\ReloadAction::class, NULL], $this->enroll($eUser, $eDateOther, ['structure' => ''] + ['deliveryStreet1' => '4 chemin du Siège'] + $address + self::VIVEA), 'adresse modifiée');
		$this->assertEquals(['4 chemin du Siège', 'Crest'], $this->getCustomerAddress($eCustomer), 'modifiée, elle va sur le compte et sur la fiche');

	}

	/**
	 * Le conseiller d'un autre réseau, qui y écrit les formations, n'ouvre ni n'écrit le panneau d'une
	 * inscription à une formation de ce réseau-ci.
	 */
	public function testUpdateOtherNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eDate] = $this->seedDate();
		$eDateEnrollment = $this->getPrepared($this->enrollConfirmed($eDate, $this->createPerson()));

		$eStructureOther = $this->getCommunity(\structure\FixtureLib::G7);

		if($this->assertDecorPresent($eStructureOther->notEmpty() and $eStructureOther->isNetwork(), 'le réseau '.\structure\FixtureLib::G7.' du décor commun') === FALSE) {
			return;
		}

		$eUserAdvisor = $this->createUser('zztest.conseiller-autre-reseau@example.org');
		$this->join($eUserAdvisor, $eStructureOther, 'advisor');

		$this->actAs($eUserAdvisor);

		$this->assertTrue($eStructureOther->getMember()->isRole('learning', \structure\Role::FULL), 'décor : il écrit les formations de son réseau');
		$this->assertTrue(is_string($this->executeView('learning/dateEnrollment:updatePersonal', ['id' => (string)$eDateEnrollment['id']])), 'il n\'ouvre pas le panneau');
		$this->assertTrue($this->update($eDateEnrollment, ['phone' => '0677777777'])[0] !== \ReloadAction::class, 'ni ne l\'écrit');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['phone'], 'rien d\'écrit');

	}

	/**
	 * Le panneau s'écrit par qui écrit la formation. Un encadrant de la date, qui pointe les présences
	 * (`DateEnrollment::canAttend()`), et un membre du réseau ne l'ouvrent ni ne l'écrivent.
	 */
	public function testUpdateRoles(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$eDateEnrollment = $this->getPrepared($this->enrollConfirmed($eDate, $this->createPerson()));

		$eUserRunner = $this->createUser('zztest.encadrant-personnel@example.org');

		$eRole = \structure\RoleLib::getCreateElement($this->eStructureNetwork);

		$fw = new \FailWatch();
		$eRole->build(\structure\RoleLib::getPropertiesCreate()($eRole), ['name' => 'zzTest encadrement', 'learning' => \structure\Role::LIMITED], new \PropertyList('create'));
		$fw->validate();

		\structure\RoleLib::create($eRole);

		// Hors build() : le formulaire des rôles ne pose le droit sur les formations que là où le réseau
		// l'ouvre, et le décor veut ce droit précis.
		$eRole['learning'] = \structure\Role::LIMITED;
		\structure\RoleLib::update($eRole, ['learning']);

		// Hors build(), comme le pose InviteLib::accept() : un membre entre par une invitation, aucun
		// formulaire ne le construit.
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUserRunner,
			'structure' => $this->eStructureNetwork,
			'role' => $eRole,
			'status' => \structure\Member::IN
		]));

		// Les rôles du réseau se lisent dans un cache que le rôle créé ici ne contient pas encore.
		\structure\RoleLib::deleteCache($this->eStructureNetwork);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/supervisor:doCreate', [
			'community' => (string)$this->eStructureNetwork['id'],
			'name' => 'zzTest Encadrant personnel',
			'role' => 'formateur',
			'description' => '',
			'email' => $eUserRunner['email'],
			'handicap' => '0',
			'contact' => '0'
		]), 'décor : la fiche de l\'encadrant');

		$eSupervisor = Supervisor::model()
			->select(Supervisor::getSelection())
			->whereCommunity($this->eStructureNetwork)
			->whereEmail($eUserRunner['email'])
			->get();

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/staff:doCreate', [
			'course' => (string)$eCourse['id'],
			'source' => 'pick',
			'supervisor' => (string)$eSupervisor['id'],
			'role' => 'formateur',
			'contact' => '0'
		]), 'décor : l\'encadrant de la formation');

		$this->actAs($eUserRunner);

		$this->assertTrue($this->getPrepared($eDateEnrollment)->canAttend(), 'décor : l\'encadrant pointe les présences');
		$this->assertTrue(is_string($this->executeView('learning/dateEnrollment:updatePersonal', ['id' => (string)$eDateEnrollment['id']])), 'l\'encadrant n\'ouvre pas le panneau');
		$this->assertTrue($this->update($eDateEnrollment, ['phone' => '0677777777'])[0] !== \ReloadAction::class, 'ni ne l\'écrit');

		$eUserMember = $this->createUser('zztest.membre-personnel@example.org');
		$this->join($eUserMember, $this->eStructureNetwork, 'member');

		$this->actAs($eUserMember);
		$this->assertTrue($this->update($eDateEnrollment, ['phone' => '0677777777'])[0] !== \ReloadAction::class, 'un membre du réseau non plus');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['phone'], 'rien d\'écrit');

	}

	/**
	 * Un panneau ouvert avant un changement de statut VIVEA ou un déplacement de date n'écrit rien.
	 * Une date que VIVEA ne finance plus ne demande plus la naissance d'une personne restée
	 * finançable : postée, elle ne s'écrit pas.
	 */
	public function testUpdateChanged(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());
		$this->fundByVivea($eCourse);

		$fingerprint = $this->getPrepared($eDateEnrollment)->getPersonalFingerprint();
		$this->updateVivea($eDateEnrollment);

		$this->assertEquals([\FailAction::class, 'DateEnrollment::changed'], $this->update($eDateEnrollment, ['phone' => '0688888888'], $fingerprint), 'statut VIVEA changé depuis l\'ouverture');

		$fingerprint = $this->getPrepared($eDateEnrollment)->getPersonalFingerprint();
		$eDateOther = $this->createDate($eCourse, 12);

		$result = $this->executePage('learning/dateEnrollment:doMove', [
			'id' => (string)$eDateEnrollment['id'],
			'date' => (string)$eDateOther['id'],
		] + self::VIVEA);
		$this->assertEquals([\ReloadAction::class, NULL], $result, 'décor : l\'équipe déplace la ligne ('.json_encode($result).')');

		$this->assertEquals([\FailAction::class, 'DateEnrollment::changed'], $this->update($eDateEnrollment, ['phone' => '0688888888'], $fingerprint), 'déplacée depuis l\'ouverture');
		$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['phone'], 'rien d\'écrit');

		// VIVEA ne finance plus la formation : la ligne garde `vivea` finançable, la date ne le lit plus.
		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters([
			'id' => (string)$eCourse['id'],
			'priceFunded' => '',
			'price' => '',
			'fundingNote' => '',
			'funding' => [],
		]), 'décor : la formation sans VIVEA');

		$eDateEnrollment = $this->getPrepared($eDateEnrollment);

		if($eDateEnrollment->isViveaFarmer() === FALSE) {
			$this->assertEquals([\ReloadAction::class, NULL], $this->update($eDateEnrollment, ['phone' => '0688888888', 'birthDate' => '1980-05-12']), 'la naissance postée');
			$this->assertEquals(['0688888888', NULL], [$this->getLine($eDateEnrollment['id'])['phone'], $this->getLine($eDateEnrollment['id'])['birthDate']], 'ne s\'écrit pas, le téléphone si');
		} else {
			$this->assertTrue(FALSE, 'décor : VIVEA ne finance plus la date');
		}

	}

	/**
	 * Une valeur que le formulaire ne propose pas, un champ à la fois et les autres bien remplis : chaque
	 * inscription la refuse par le message de ce champ et n'écrit rien. Les champs qui se demandent selon le
	 * statut VIVEA ou selon l'adresse se jugent pourtant après eux.
	 */
	public function testForgedValues(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eDate] = $this->seedDate();
		$this->fundByVivea($eCourse);

		$eCourseOnline = $this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE);
		$eCourseOnline['offer'] = Course::NETWORK;
		CourseLib::update($eCourseOnline, ['offer']);
		$this->createLessonWritten($this->createChapter($eCourseOnline, 'zzTest module'), 'zzTest leçon', 10);
		$this->fundByVivea($eCourseOnline);

		$eUser = $this->createPerson();

		$public = [
			'firstName' => 'Zztest',
			'lastName' => 'Valeurs',
			'structureName' => 'zzTest structure',
			'commitment' => ['presence', 'cancel', 'conditions'],
		];

		$routes = [
			'le compte' => ['DateEnrollment', fn(array $input) => $this->enroll($eUser, $eDate, $input)],
			'la page publique' => ['DateEnrollment', function(array $input) use($eDate, $public): array {

				$this->actAs(new \user\User());
				$result = $this->executePage('reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/formations/'.$eDate['id'].'/:doCreate', $input + $public + ['email' => 'zztest.valeurs-public@example.org', 'structure' => ''] + self::PERSONAL);
				$this->actAs($this->eUserAdmin);

				return $result;

			}],
			'l\'équipe' => ['DateEnrollment', fn(array $input) => $this->executePage('learning/dateEnrollment:doCreateByCommunity', $input + $public + ['email' => 'zztest.valeurs-equipe@example.org', 'date' => (string)$eDate['id'], 'source' => 'person'] + self::PERSONAL)],
			'la formation en ligne' => ['Enrollment', function(array $input) use($eUser, $eCourseOnline): array {

				$this->actAs($eUser);
				$result = $this->executePage('learning/enrollment:doCreate', $input + ['course' => (string)$eCourseOnline['id'], 'structure' => '', 'fundingRequested' => '0', 'conditions' => '1'] + self::PERSONAL);
				$this->actAs($this->eUserAdmin);

				return $result;

			}],
		];

		$long = str_repeat('z', 300);

		$forged = [
			['vivea', 'zztest', 'vivea.check'],
			['vivea', '', 'vivea.required'],
			['vivea', ['zztest'], 'vivea.check'],
			['sex', 'zztest', 'sex.check'],
			['birthDate', 'zztest', 'birthDate.check'],
			['phone', $long, 'phone.check'],
			['deliveryStreet1', $long, 'deliveryStreet1.check'],
			['deliveryPostcode', $long, 'deliveryPostcode.check'],
			['deliveryCity', $long, 'deliveryCity.check'],
			['viveaAlready', 'zztest', 'viveaAlready.check'],
			['trainee', 'zztest', 'trainee.check'],
		];

		$filled = self::VIVEA + ['trainee' => DateEnrollment::FARMER];

		foreach($routes as $who => [$module, $send]) {

			foreach($forged as [$property, $value, $fail]) {

				// Une formation en ligne ne demande ni l'un ni l'autre
				if($module === 'Enrollment' and in_array($property, ['viveaAlready', 'trainee'], TRUE)) {
					continue;
				}

				$this->assertEquals([\FailAction::class, $module.'::'.$fail], $send([$property => $value] + $filled), $who.', '.$property.' '.(is_array($value) ? 'en liste' : '« '.substr($value, 0, 6).' »'));

			}

		}

		$this->assertEquals(0, DateEnrollment::model()->whereDate($eDate)->count() + Enrollment::model()->whereCourse($eCourseOnline)->count(), 'aucune inscription refusée ne s\'écrit');

		$devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

		foreach($routes as $who => [, $send]) {
			$result = $send($filled);
			$this->assertTrue(in_array($result[0], [\RedirectAction::class, \ReloadAction::class, \ViewAction::class], TRUE), $who.' : la même demande, bien remplie, passe ('.($result[1] ?? $result[0]).')');
		}

		\mail\MailSetting::$devSendOnly = $devSendOnly;

		$this->assertEquals([3, 1], [DateEnrollment::model()->whereDate($eDate)->count(), Enrollment::model()->whereCourse($eCourseOnline)->count()], 'une inscription par envoi accepté');

	}

	private function seedDate(): array {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eCourse['catalog'] = Course::ACCEPTED;
		CourseLib::updateCatalog($eCourse);

		return [$eCourse, $this->createDate($eCourse, 10)];

	}

	private function setPrice(Course $eCourse, string $price): void {

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters([
			'id' => (string)$eCourse['id'],
			'priceFunded' => '',
			'price' => $price,
			'fundingNote' => '',
		]), 'décor : le prix de la formation');

	}

	/**
	 * Le panneau du membre, ce que `getMemberInput()` d'`EnrollmentAnswer` poste, `$input` par-dessus.
	 */
	private function enroll(\user\User $eUser, Date $eDate, array $input): array {

		$this->actAs($eUser);

		$result = $this->executePage('learning/dateEnrollment:doCreate', array_filter($input + [
			'date' => (string)$eDate['id'],
			'commitment' => ['presence', 'cancel', 'conditions'],
			'structure' => '',
			'trainee' => DateEnrollment::FARMER,
		] + self::PERSONAL, fn($value) => $value !== NULL));

		$this->actAs($this->eUserAdmin);

		return $result;

	}

	/** Le panneau du membre, rendu sur ce que sa page prépare. */
	private function getForm(\user\User $eUser, Date $eDate): \Dom\HTMLDocument {

		$this->actAs($eUser);

		$data = $this->executeView('learning/dateEnrollment:create', ['date' => (string)$eDate['id']]);
		$body = new DateEnrollmentUi()->create($data->e, $data->status)->body;

		$this->actAs($this->eUserAdmin);

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$body.'</body></html>', LIBXML_NOERROR);

	}

	/**
	 * Les champs personnels que le résumé du compte porte, puis ceux que le formulaire demande hors de lui.
	 *
	 * @return array{string[], string[]}
	 */
	private function getPersonalPlaces(\Dom\HTMLDocument $document): array {

		$known = [];
		$asked = [];

		foreach(['phone', 'trainee', 'birthDate', 'sex'] as $property) {

			foreach($document->querySelectorAll('[data-wrapper="'.$property.'"]') as $wrapper) {

				if($wrapper->closest('.learning-known') === NULL) {
					$asked[] = $property;
				} else {
					$known[] = $property;
				}

			}

		}

		return [$known, $asked];

	}

	/** Ce que le navigateur enverrait du formulaire sans que la personne y touche. */
	private function getInputs(\Dom\HTMLDocument $document): array {

		$inputs = [];

		foreach($document->querySelectorAll('input[name]') as $input) {

			if(
				in_array($input->getAttribute('type'), ['radio', 'checkbox'], TRUE) === FALSE or
				$input->hasAttribute('checked')
			) {
				$inputs[$input->getAttribute('name')] = $input->getAttribute('value') ?? '';
			}

		}

		return $inputs;

	}

	/** @return array<string, array{?string, ?string}> le prix et ce qui le suit, par réponse */
	private function getViveaPrices(\Dom\HTMLDocument $document): array {

		$prices = [];

		foreach($document->querySelectorAll('input[name="vivea"]') as $input) {

			$item = $input->closest('.field-radio-group-item');
			$read = fn(string $selector): ?string => ($node = $item->querySelector($selector)) ? str_replace(["\u{a0}", "\u{202f}"], ' ', trim($node->textContent)) : NULL;

			$prices[$input->getAttribute('value')] = [$read('.learning-price'), $read('.util-annotation')];

		}

		return $prices;

	}

	private function updateVivea(DateEnrollment $eDateEnrollment): void {

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/dateEnrollment:doUpdateVivea', [
			'id' => (string)$eDateEnrollment['id'],
			'vivea' => DateEnrollment::FARMER,
		]), 'décor : l\'équipe la passe en finançable');

	}

	private function getPrepared(DateEnrollment $eDateEnrollment): DateEnrollment {
		return $this->getLine($eDateEnrollment['id']);
	}

	private function getCustomerAddress(\selling\Customer $eCustomer): array {

		$eCustomer = \selling\Customer::model()
			->select(['deliveryStreet1', 'deliveryCity'])
			->whereId($eCustomer['id'])
			->get();

		return [$eCustomer['deliveryStreet1'], $eCustomer['deliveryCity']];

	}

	private function update(DateEnrollment $eDateEnrollment, array $input, ?string $fingerprint = NULL): array {

		return $this->executePage('learning/dateEnrollment:doUpdatePersonal', [
			'id' => (string)$eDateEnrollment['id'],
			'fingerprint' => $fingerprint ?? $this->getLine($eDateEnrollment['id'])->getPersonalFingerprint(),
		] + $input);

	}

}
?>
