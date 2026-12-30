<?php
namespace cash;

require_once LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php';
require_once LIME_DIRECTORY.'/framework/util/test/ScreenNodeFixture.php';

/**
 * Une opération de caisse sur un compte de TVA ne partage pas son montant entre un hors taxe et une TVA.
 *
 * « Autre opération » accepte un compte en 445, dont le montant est déjà une taxe. Le panneau tirait pourtant une TVA de cette
 * taxe dès qu'un taux était tapé : 20,00 au 44566 à 20 % donnaient deux lignes, 16,67 et 3,33, et la déclaration ne comptait
 * que 3,33. L'import écrit maintenant une seule ligne, que l'onglet « Contrôle » signale avec le geste à faire.
 *
 * Le panneau est celui que rend la page, joué sous node, et ce qu'il envoie est enregistré par la page.
 *
 * Lancement : dev/test package=cash file=TaxAccount
 */
class TaxAccountTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;
	use \util\ScreenNodeFixture;

	public function setUp(): void {

		parent::setUp();

		$this->requireFinancialYear();
		$this->setAdminOnline();
		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE);

		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), [
			'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
			'vatFrequency' => \financialYear\FinancialYear::QUARTERLY,
		]);

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** À la saisie, dans l'ordre que la structure veut. */
	public function testEntryKeepsTheTaxWhole(): void {

		$orders = [
			'le compte, le montant, le taux' => [['account', '44566'], ['amountIncludingVat', '20'], ['vatRate', '20']],
			'le compte, le taux, le montant' => [['account', '44566'], ['vatRate', '20'], ['amountIncludingVat', '20']],
			'la TVA collectée' => [['account', '44571'], ['amountIncludingVat', '20'], ['vatRate', '20']],
			'une charge, puis la taxe' => [['account', '607'], ['amountIncludingVat', '20'], ['vatRate', '20'], ['account', '44566'], ['vatRate', '20']],
		];

		foreach($orders as $label => $fields) {
			$this->assertEquals([20.0, 20.0, 0.0, 20.0], $this->play($this->getCreateForm(), $fields)['amounts'], $label);
		}

		$this->assertEquals([24.0, 20.0, 4.0, 20.0], $this->play($this->getCreateForm(), [['account', '607'], ['amountIncludingVat', '24'], ['vatRate', '20']])['amounts'], 'une charge garde sa TVA');
		$this->assertEquals([24.0, 20.0, 4.0, 20.0], $this->play($this->getCreateForm(), [['account', '44566'], ['amountIncludingVat', '24'], ['vatRate', '20'], ['account', '607'], ['vatRate', '20']])['amounts'], 'la taxe, puis une charge');

	}

	/** À la modification, le compte change et le taux reste. */
	public function testUpdateFollowsTheAccount(): void {

		$id = $this->record($this->play($this->getCreateForm(), [['account', '607'], ['amountIncludingVat', '24'], ['vatRate', '20']]));

		$this->assertEquals([24.0, 24.0, 0.0, 20.0], $this->play($this->getUpdateForm($id), [['account', '44566']])['amounts'], 'de la charge à la taxe');
		$this->assertEquals([24.0, 20.0, 4.0, 20.0], $this->play($this->getUpdateForm($id), [['account', '44566'], ['account', '607']])['amounts'], 'de la charge à la taxe, puis retour');
		$this->assertEquals([24.0, 20.01, 3.99, 20.0], $this->play($this->getUpdateForm($id), [['vat', '3.99'], ['amountExcludingVat', '20.01'], ['account', '606']])['amounts'], 'd\'une charge à l\'autre, la TVA tapée reste');

		$this->replaySave('doUpdate', $this->play($this->getUpdateForm($id), [['account', '44566']])['sent']);
		$this->assertEquals(['44566', 24.0, 0.0, 20.0], $this->getStored($id), 'la taxe enregistrée');

		// Une taxe partagée avant ce changement garde ses montants tant que personne ne les retouche
		Cash::model()->whereId($id)->update(['amountExcludingVat' => 20.0, 'vat' => 4.0]);

		$this->assertEquals([24.0, 20.0, 4.0, 20.0], $this->play($this->getUpdateForm($id), [])['amounts'], 'ouverte sans rien changer');
		$this->assertEquals([24.0, 24.0, 0.0, 20.0], $this->play($this->getUpdateForm($id), [['vatRate', '20.0']])['amounts'], 'le taux tapé de nouveau');

	}

	/** De la saisie à la déclaration : une seule ligne de TVA, signalée et pas comptée. */
	public function testImportWritesOneTaxLine(): void {

		foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

			$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE, $accountingType);

			$before = $this->getBox();
			$id = $this->record($this->play($this->getCreateForm(), [['account', '44566'], ['amountIncludingVat', '20'], ['vatRate', '20']]));

			CashLib::validateUntilDate($this->getRegister(), \Clock::date());
			$this->importCash();

			$hash = Cash::model()->whereId($id)->getValue('accountingHash');
			$this->assertTrue($hash !== NULL, $accountingType.' : l\'opération est importée');

			$cOperation = \journal\OperationLib::getByHash((string)$hash);
			$lines = array_values($cOperation->makeArray(fn(\journal\Operation $eOperation) => [substr($eOperation['accountLabel'], 0, 3), $eOperation['type'], $eOperation['amount'], (float)$eOperation['vatRate']]));
			sort($lines);

			$this->assertEquals([['445', \journal\Operation::DEBIT, 20.0, 20.0], [substr($this->getRegister()['accountNumber'], 0, 3), \journal\Operation::CREDIT, 20.0, 0.0]], $lines, $accountingType.' : une ligne de TVA et la caisse');

			$this->assertEquals($before, $this->getBox(), $accountingType.' : la déclaration ne la compte pas');

			$cOperationUnlinked = \vat\VatLib::getUnlinkedOperations($this->getPeriod())->find(fn(\journal\Operation $eOperation) => $eOperation['hash'] === $hash);
			$this->assertEquals([20.0], array_values($cOperationUnlinked->makeArray(fn(\journal\Operation $eOperation) => $eOperation['amount'])), $accountingType.' : l\'onglet « Contrôle » la signale en entier');

		}

	}

	private function getPeriod(): \Search {
		return new \Search(['minDate' => \Clock::date(), 'maxDate' => \Clock::date(), 'financialYear' => new \financialYear\FinancialYear()]);
	}

	private function getBox(): float {

		$eFinancialYear = \financialYear\FinancialYearLib::getById($this->getFinancialYear()['id']);

		return round(\vat\VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, $this->getPeriod(), precision: 2)['0702'] ?? 0.0, 2);

	}

	/** Enregistre ce que le panneau envoie, et rend l'opération créée. */
	private function record(array $played): int {

		$this->replaySave('doCreate', $played['sent']);

		return Cash::model()
			->sort(['id' => SORT_DESC])
			->getValue('id');

	}

	private function replaySave(string $name, string $sent): void {

		parse_str($sent, $input);

		$thrown = $this->replayPage('cash/cash', $name, 'POST', \user\ConnectionLib::getOnline(), $input + ['structure' => (string)$this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \RedirectAction or $thrown instanceof \ReloadAction or $thrown instanceof \ViewAction, $name.' : l\'opération est enregistrée, '.$this->describeThrown($thrown));

	}

	private function getStored(int $id): array {

		$eCash = Cash::model()
			->select(['accountNumber', 'amountExcludingVat', 'vat', 'vatRate'])
			->whereId($id)
			->get();

		return [$eCash['accountNumber'], $eCash['amountExcludingVat'], $eCash['vat'], $eCash['vatRate']];

	}

	private function getCreateForm(): string {

		return $this->getForm('create', [
			'register' => (string)$this->getRegister()['id'],
			'source' => Cash::OTHER,
			'type' => Cash::DEBIT,
			'date' => \Clock::date(),
		]);

	}

	private function getUpdateForm(int $id): string {
		return $this->getForm('update', ['id' => (string)$id]);
	}

	/** Le panneau que la page rend. */
	private function getForm(string $name, array $input): string {

		$input['structure'] = (string)$this->eStructure['id'];

		$thrown = $this->replayPage('cash/cash', $name, 'GET', \user\ConnectionLib::getOnline(), $input);

		$this->assertDecorPresent($thrown instanceof \ViewAction, 'le panneau s\'ouvre, '.$this->describeThrown($thrown));

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$view = $this->getView('cash/cash', $name);
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		// Le panneau lit la structure dans la requête, que le rejeu a déjà rendue
		$getInitial = $_GET;
		$_GET = $input;

		try {
			$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			$_GET = $getInitial;
		}

		return '<div id="'.($name === 'create' ? 'panel-cash-create' : 'panel-cash-update').'">'.$panel->dialogOpen.$panel->body.$panel->footer.$panel->dialogClose.'</div>';

	}

	/**
	 * Remplit chaque champ du panneau et le quitte.
	 *
	 * @param array{0: string, 1: string}[] $fields Le champ et sa valeur
	 * @return array{amounts: float[], sent: string} Le TTC, le HT, la TVA et le taux, puis ce que « Enregistrer » enverrait
	 */
	private function play(string $form, array $fields): array {

		$choices = [];

		foreach($fields as [$name, $value]) {
			if($name === 'account') {
				$this->openAccount($value, 'Compte du décor '.$value);
				$cAccount = new \Collection([\account\AccountLib::askByClass($value, $this->getFinancialYear())]);
				\account\AccountLib::applyVatRule($this->eStructure, $cAccount, $this->getFinancialYear(), \Clock::date());
				$choices[$value] = \account\AccountUi::getAutocomplete($this->eStructure, $cAccount->first(), new \Search(['withVat' => TRUE]));
			}
		}

		$played = $this->playScreen(
			['framework/util/static/js/form.js', 'accounting/cash/static/js/cash.js'],
			['form' => $form],
			[],
			'
				open(screens.form);

				const choices = '.json_encode($choices, JSON_FORCE_OBJECT).';

				'.json_encode($fields).'.forEach(([name, value]) => {
					if(name === "account") {
						vm.runInContext("AutocompleteField", context).apply(get(`[data-autocomplete-field="accountNumber"]`), choices[value]);
					} else {
						type(get(`[name="${name}"]`), value);
						leave(get(`[name="${name}"]`));
					}
				});

				// Le libellé est exigé d\'une « Autre opération »
				document.querySelectorAll(`[name="description"]`).forEach(description => { description.value = "Taxe du décor"; });

				return {
					amounts: ["amountIncludingVat", "amountExcludingVat", "vat", "vatRate"].map(name => parseFloat(get(`[name="${name}"]`).value) || 0),
					sent: [...new context.FormData(get("form"))].map(([name, value]) => encodeURIComponent(name) +"="+ encodeURIComponent(value)).join("&")
				};
			'
		) ?? ['amounts' => [], 'sent' => ''];

		// Un montant rond revient de node en entier
		return ['amounts' => array_map(floatval(...), $played['amounts'])] + $played;

	}

}
?>
