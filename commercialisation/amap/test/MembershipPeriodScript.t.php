<?php
namespace amap;

/**
 * Au panneau « Enregistrer une adhésion », la fin suit le début tant que personne ne l'a choisie
 * (`AmapMembership`, `membership.js`).
 *
 * Ce qui s'y prouve :
 *
 * 1. un début changé repose la fin que le serveur propose pour ce début (`MembershipLib::getDefaultEndAt()`), un an
 *    jour pour jour ou à la date de renouvellement de l'AMAP, années bissextiles et fins de mois comprises ;
 * 2. une fin choisie reste quand le début change ensuite, et un début vidé ne touche pas à la fin ;
 * 3. le panneau porte la règle de l'AMAP à l'enregistrement, et pas à la modification d'une adhésion ;
 * 4. à la modification, une fin déjà passée fait demander « Enregistrer » avant d'écrire, l'adhésion expirant
 *    sur place et ne se modifiant plus (`MembershipLib::update()`). Une fin ramenée ce jour ou plus tard, ou
 *    vidée, retire la question.
 *
 * Le JavaScript livré tourne sous node, chaque geste passant par le gestionnaire de `change` qu'il déclare. Un
 * sélecteur que la simulation ne connait pas lève, pour qu'un sélecteur renommé fasse rougir le test.
 *
 * Lancement : dev/test package=amap file=MembershipPeriodScript
 */
class MembershipPeriodScriptTest extends \Test {

	const SCRIPT = LIME_DIRECTORY.'/commercialisation/amap/static/js/membership.js';

	public function testTheEndFollowsTheStartUnderTheRuleOfTheServer(): void {

		$starts = ['2026-12-23', '2027-01-01', '2027-03-01', '2028-02-29', '2028-03-01', '2027-08-31', '2027-09-01', '2027-02-28'];

		$eConfigurationAnniversary = new Configuration([
			'membershipRenewAt' => Configuration::ANNIVERSARY,
			'membershipRenewDate' => NULL
		]);

		$this->assertEquals(
			array_map(fn(string $startAt): string => MembershipLib::getDefaultEndAt($eConfigurationAnniversary, $startAt), $starts),
			array_map(fn(string $startAt): ?string => $this->play('', [['startAt', $startAt]]), $starts),
			'un an jour pour jour'
		);

		foreach(['2026-08-31', '2028-02-29', '2026-12-31'] as $renewDate) {

			$eConfigurationFixed = new Configuration([
				'membershipRenewAt' => Configuration::FIXED_DATE,
				'membershipRenewDate' => $renewDate
			]);

			$this->assertEquals(
				array_map(fn(string $startAt): string => MembershipLib::getDefaultEndAt($eConfigurationFixed, $startAt), $starts),
				array_map(fn(string $startAt): ?string => $this->play($renewDate, [['startAt', $startAt]]), $starts),
				'la prochaine date de renouvellement, posée au '.$renewDate
			);

		}

	}

	public function testAChosenEndStays(): void {

		$this->assertEquals('2027-06-30', $this->play('', [['endAt', '2027-06-30'], ['startAt', '2027-01-15']]), 'la fin choisie reste quand le début change ensuite');
		$this->assertEquals('2028-01-14', $this->play('', [['startAt', '2027-01-15']]), 'témoin : sans choix, elle suit');
		$this->assertEquals('2027-12-22', $this->play('', [['startAt', '']]), 'un début vidé laisse la fin proposée à l\'ouverture');

	}

	public function testOnlyTheRegistrationCarriesTheRule(): void {

		$eMembership = new Membership([
			'startAt' => '2026-12-23',
			'endAt' => '2027-08-31',
			'eConfiguration' => new Configuration([
				'membershipRenewAt' => Configuration::FIXED_DATE,
				'membershipRenewDate' => '2026-08-31'
			])
		]);

		$html = MembershipUi::getPeriodField(new \util\FormUi(), $eMembership);

		$this->assertTrue(str_contains($html, 'data-membership-end="default"'), 'à l\'enregistrement, la fin suit le début');
		$this->assertTrue(str_contains($html, 'data-renew-date="2026-08-31"'), 'sous la date de renouvellement de l\'AMAP');

		$html = MembershipUi::getPeriodField(new \util\FormUi(), new Membership([
			'id' => 1,
			'startAt' => '2026-12-23',
			'endAt' => '2027-08-31'
		]));

		$this->assertFalse(str_contains($html, 'data-membership-end'), 'une adhésion enregistrée garde sa fin');
		$this->assertTrue(str_contains($html, 'value="2027-08-31"'), 'témoin : le champ porte sa fin');

	}

	public function testAPassedEndAsksBeforeItIsSaved(): void {

		$this->setClock('2027-03-10 10:00:00');

		$html = html_entity_decode(new MembershipUi()->update(new Membership([
			'id' => 1,
			'customer' => new \selling\Customer(['firstName' => 'Prune', 'lastName' => 'Vial', 'type' => \selling\Customer::PRIVATE, 'name' => 'Prune Vial']),
			'startAt' => '2026-12-23',
			'endAt' => '2027-12-22',
			'origin' => NULL,
			'amount' => NULL,
			'sale' => new \selling\Sale(),
			'eConfiguration' => new Configuration(['cMembershipPrice' => new \Collection()])
		]), [])->body, ENT_QUOTES);

		$this->assertEquals(1, preg_match('/<form [^>]*data-today="([^"]*)"[^>]*data-passed-confirm="([^"]*)"/', $html, $matches), 'le panneau porte le jour et la question');

		[, $today, $question] = $matches + [NULL, '', ''];

		$this->assertEquals('2027-03-10', $today, 'le jour est celui du serveur');
		$this->assertEquals('Enregistrer une fin déjà passée ? L\'adhésion sera expirée, et vous ne pourrez plus la modifier.', $question, 'la question dit ce que le geste change');
		$this->assertFalse(str_contains($html, 'data-confirm='), 'rien n\'est demandé à l\'ouverture');

		$this->assertEquals([$question], $this->ask($today, $question, ['2027-03-09']), 'la veille');
		$this->assertEquals([NULL], $this->ask($today, $question, ['2027-03-10']), 'une adhésion court encore son dernier jour');
		$this->assertEquals([$question, NULL], $this->ask($today, $question, ['2027-03-09', '2027-06-30']), 'une fin corrigée retire la question');
		$this->assertEquals([$question, NULL], $this->ask($today, $question, ['2027-03-09', '']), 'une fin vidée aussi, le refus étant celui de la saisie');

	}

	/** La question que le bouton du panneau de modification porte après chaque fin saisie. */
	private function ask(string $today, string $question, array $ends): ?array {

		$script = 'const listeners = [];
			const document = {delegateEventListener: (type, selector, callback) => listeners.push([type, selector, callback])};
			'.file_get_contents(self::SCRIPT).'
			const attributes = {};
			const submit = {
				setAttribute: (name, value) => { attributes[name] = value; },
				removeAttribute: name => { delete attributes[name]; }
			};
			const form = {
				dataset: {today: '.json_encode($today).', passedConfirm: '.json_encode($question).'},
				qs: selector => {
					if(selector !== \'[type="submit"]\') {
						throw new Error("Sélecteur inconnu : " + selector);
					}
					return submit;
				}
			};
			const input = {value: "", firstParent: selector => {
				if(selector !== "form") {
					throw new Error("Parent inconnu : " + selector);
				}
				return form;
			}};
			const found = listeners.filter(([type, selector]) => type === "change" && selector === \'#amap-membership-update [name="endAt"]\');
			if(found.length !== 1) {
				throw new Error("Aucun gestionnaire de la fin");
			}
			console.log(JSON.stringify('.json_encode($ends).'.map(value => {
				input.value = value;
				found[0][2]({delegateTarget: input});
				return attributes["data-confirm"] ?? null;
			})));';

		return $this->evalNode($script);

	}

	/** La fin affichée après les gestes donnés, sur un panneau ouvert du 23/12/2026 au 22/12/2027. */
	private function play(string $renewDate, array $steps): ?string {

		$script = 'const listeners = [];
			const document = {delegateEventListener: (type, selector, callback) => listeners.push([type, selector, callback])};
			'.file_get_contents(self::SCRIPT).'
			const period = {
				dataset: {membershipEnd: "default", renewDate: '.json_encode($renewDate).'},
				qs: selector => {
					if(selector !== \'[name="endAt"]\') {
						throw new Error("Sélecteur inconnu : " + selector);
					}
					return fields.endAt;
				}
			};
			const field = value => ({value: value, firstParent: selector => {
				if(selector !== "[data-membership-end]") {
					throw new Error("Parent inconnu : " + selector);
				}
				return period;
			}});
			const fields = {startAt: field("2026-12-23"), endAt: field("2027-12-22")};
			for(const [name, value] of '.json_encode($steps).') {
				fields[name].value = value;
				const found = listeners.filter(([type, selector]) => type === "change" && selector === \'[data-membership-end] [name="\' + name + \'"]\');
				if(found.length !== 1) {
					throw new Error("Aucun gestionnaire pour " + name);
				}
				found[0][2]({delegateTarget: fields[name]});
			}
			console.log(JSON.stringify({endAt: fields.endAt.value}));';

		return $this->evalNode($script)['endAt'] ?? NULL;

	}

}
