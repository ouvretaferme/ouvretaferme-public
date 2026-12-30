<?php
namespace company;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La première étape de l'inscription à la comptabilité cherche dans l'annuaire le SIRET que l'on tape, puis celui que l'on
 * corrige dans la fiche reconnue. La fiche est celle du dernier SIRET, même tapé avant la réponse au premier. L'annuaire, un
 * service extérieur, n'est interrogé qu'une fois pour un même SIRET, sauf quand la demande est restée sans réponse.
 *
 * Sans base : la structure est construite à la main, et l'annuaire est la réponse que rend `/main/place:siret`.
 *
 * Lancement : dev/test package=company file=OnboardingSiretLatest
 */
class OnboardingSiretLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testStructureIsTheOneOfTheLastSiret(): void {

		$this->assertEquals([['11111111100011', '22222222200022'], ['Les Deuxièmes', '222 222 222 00022']], $this->play(NULL, '
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			type(get(`[name="siretQuery"]`), "222 222 222 00022");
			await answer(1, answers.second);
			await answer(0, answers.first);
			return [getAsked(), getKnown()];
		'), 'un SIRET corrigé avant la réponse au premier se cherche aussi, et sa structure reste affichée');

	}

	public function testUnknownSiretDoesNotHideTheLastOne(): void {

		$this->assertEquals([FALSE, TRUE], $this->play(NULL, '
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			type(get(`[name="siretQuery"]`), "222 222 222 00022");
			await answer(0, answers.unknown);
			const refused = isShown("[data-onboarding-siret-error]");
			await answer(1, answers.second);
			return [refused, isShown(`[data-onboarding-block="known"]`)];
		'), 'le premier SIRET, inconnu de l\'annuaire, ne se dit pas introuvable sous le second');

	}

	public function testCorrectedSiretIsTheLastOne(): void {

		$this->assertEquals([['22222222200022', '33333333300033'], ['Les Troisièmes', '333 333 333 00033']], $this->play('11111111100011', '
			["222 222 222 00022", "333 333 333 00033"].forEach(siret => {
				type(get(`[name="siret"]`), siret);
				leave(get(`[name="siret"]`));
			});
			await answer(1, answers.third);
			await answer(0, answers.second);
			return [getAsked(), getKnown()];
		'), 'un SIRET de la fiche corrigé deux fois de suite garde la structure du second');

	}

	public function testSiretLeftWithoutAnswerIsAskedAgain(): void {

		$this->assertEquals([['11111111100011', '11111111100011'], ['Les Premiers', '111 111 111 00011']], $this->play(NULL, '
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			await cut(0);
			type(get(`[name="siretQuery"]`), "111 111 111 0001");
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			await answer(1, answers.first);
			return [getAsked(), getKnown()];
		'), 'le réseau coupé pendant la recherche, le même SIRET retapé se cherche de nouveau');

	}

	public function testUnknownSiretIsAskedOnce(): void {

		$this->assertEquals([['11111111100011']], $this->play(NULL, '
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			await answer(0, answers.unknown);
			type(get(`[name="siretQuery"]`), "111 111 111 0001");
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			return [getAsked()];
		'), 'un SIRET que l\'annuaire ne connait pas, retapé, ne l\'interroge pas une seconde fois');

	}

	public function testEnterHeldDownAsksOnce(): void {

		$this->assertEquals([1, 2], $this->play(NULL, '
			const press = isRepeated => get(`[name="siretQuery"]`).dispatchEvent(Object.assign(new CustomEvent("keydown", {bubbles: true}), {key: "Enter", repeat: isRepeated}));
			type(get(`[name="siretQuery"]`), "111 111 111 00011");
			await answer(0, answers.unknown);
			const typed = requests.length;
			press(false);
			press(true);
			press(true);
			return [typed, requests.length];
		'), 'Entrée relance la recherche une fois, et non à chaque répétition de la touche tenue');

	}

	private function play(?string $siret, string $scenario): ?array {

		$eStructure = new \structure\Structure([
			'id' => PHP_INT_MAX, 'name' => 'Essai',
			'siret' => $siret, 'legalName' => NULL, 'legalCategory' => NULL, 'legalStreet1' => NULL, 'legalPostcode' => NULL, 'legalCity' => NULL,
			'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR]),
		]);

		// L'étape seule : les suivantes et l'aperçu demandent l'exercice et ses comptes
		$step = new \ReflectionMethod(OnboardingUi::class, 'getStepStructure')->invoke(new OnboardingUi(), $eStructure, NULL, NULL);

		$getAnswer = fn(string $siret, string $name): array => ['result' => [
			'siret' => $siret, 'legalName' => $name, 'legalCategory' => NULL, 'legalStreet1' => '1 rue du Bourg', 'legalPostcode' => '63000', 'legalCity' => 'Clermont-Ferrand',
		]];

		return $this->playScreen(
			['main/main/static/js/onboarding.js', 'accounting/company/static/js/onboarding.js'],
			['step' => '<div id="company-onboarding" class="onboarding" data-step="1" onrender="CompanyOnboarding.start(this)">'.$step.'</div>'],
			[
				'first' => $getAnswer('11111111100011', 'Les Premiers'),
				'second' => $getAnswer('22222222200022', 'Les Deuxièmes'),
				'third' => $getAnswer('33333333300033', 'Les Troisièmes'),
				'unknown' => ['result' => NULL],
			],
			'
				const getAsked = () => requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("siret"));
				const getKnown = () => ["legalName", "siret"].map(name => get(`[data-onboarding-block="known"] [name="${name}"]`).value);
				const isShown = selector => get(selector).classList.contains("hide") === false;
				open(screens.step);
				'.$scenario
		);

	}

}
?>
