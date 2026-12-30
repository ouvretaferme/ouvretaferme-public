<?php
namespace account;

/**
 * Les comptes de personnel (64), sauf la médecine du travail, et de cession d'immobilisations (757) des plans génériques ne désignent aucun compte de TVA.
 *
 * Un salaire, une cotisation sociale ou la rémunération de l'exploitant ne paient ni une livraison ni une prestation
 * d'un assujetti (CGI, art. 256 A ; CGI, art. 256 ; repris au 1er janvier 2027 par CIBS, art. L211-22, et
 * CIBS, art. L211-4) : aucun compte de TVA ne leur revient. Le premier exercice d'une structure copie le plan générique de
 * son type, et une structure sans exercice le lit (`AccountLib::askAll()`).
 * La cession d'une immobilisation est exonérée, sauf si le bien a ouvert droit à déduction, même partielle, à son achat
 * (article 261 du CGI, 3, 1° a). À partir du 1er janvier 2027, elle ne l'est plus que pour un bien utilisé exclusivement
 * pour des opérations exonérées (CIBS, art. L213-79) ou dont la TVA d'achat a été payée puis exclue en entier du droit à
 * déduction par la loi (CIBS, art. L213-80). Le plan ne peut pas en décider pour la structure.
 * Le plan association liait les premiers au 44566 et les seconds au 44571 jusqu'à
 * migration/2026-12-12-plan-association-comptes-sans-tva.md.
 *
 * Le premier cas lit le plan générique tel quel. Le second pose le sien dans la transaction.
 *
 * Lancement : dev/test package=account file=GenericAccountVat
 */
class GenericAccountVatTest extends AccountingTest {

	/**
	 * La médecine du travail, au 64 par nature, paie un service interentreprises soumis à la TVA
	 * (BOI-TVA-CHAMP-10-10-60-50) : seul compte de personnel à en désigner un.
	 */
	private const OCCUPATIONAL_HEALTH = '6475';

	public function testGenericPersonnelAccountsCarryNoVatAccount(): void {

		foreach([\company\Plan::AGRICULTURAL, \company\Plan::ASSOCIATION, \company\Plan::GENERAL] as $type) {

			$cGenericAccount = \company\GenericAccountLib::deferred($type);

			$this->assertTrue($cGenericAccount->contains(fn($e) => $e['class'] === AccountSetting::EMPLOYEE_SALARY_CLASS), 'plan '.$type.' : le 641 est au plan');

			$linked = $cGenericAccount
				->find(fn($e) => (
					(
						str_starts_with($e['class'], '64') or
						AccountLabelLib::isFromClass($e['class'], AccountSetting::PRODUCT_ASSET_VALUE_CLASS)
					) and
					$e['class'] !== self::OCCUPATIONAL_HEALTH and
					$e['vatClass'] !== NULL
				))
				->getColumn('class');

			$this->assertEquals([], array_values($linked), 'plan '.$type.' : aucun compte de personnel ni de cession ne désigne un compte de TVA');

		}

	}

	/**
	 * Le script de migration/2026-12-29-comptes-sans-tva.md donne leur compte de TVA aux comptes livrés sans, redresse le
	 * 665 et le 765 des associations et vide le texte vide du 21. Une cession ou une concession de droits est une
	 * prestation de services (article 256 du CGI, IV, 1°), et un escompte accordé réduit la base de la vente (article 267
	 * du CGI, II, 1°). Le décor pose dans la transaction le plan tel qu'il était livré, et un 651 rattaché ailleurs.
	 */
	public function testScriptLinksTheDeliveredAccounts(): void {

		$cases = [
			\company\Plan::AGRICULTURAL => [
				'60' => [NULL, NULL], '619' => [NULL, '44566'], '651' => [NULL, '44566'], '665' => ['44571', '44571'], '751' => [NULL, '44571'],
			],
			\company\Plan::ASSOCIATION => [
				'651' => ['4452', '4452'], '6475' => [NULL, '44566'], '665' => ['44566', '44571'], '751' => ['44571', '44571'], '765' => ['44571', '44566'],
			],
			\company\Plan::GENERAL => [
				'21' => ['', NULL], '4091' => [NULL, '44566'], '4191' => [NULL, '44571'], '6475' => [NULL, '44566'],
				'651' => [NULL, '44566'], '6511' => [NULL, '44566'], '6516' => [NULL, '44566'], '6518' => [NULL, '44566'],
				'653' => [NULL, NULL], '665' => [NULL, '44571'], '751' => [NULL, '44571'], '7511' => [NULL, '44571'],
				'7516' => [NULL, '44571'], '7518' => [NULL, '44571'], '765' => [NULL, '44566'],
			],
		];

		$read = fn(string $type, int|string $class) => \company\GenericAccount::model()
			->select(['id', 'vatClass'])
			->wherePlan(\company\PlanLib::getLastByType($type))
			->whereClass((string)$class)
			->get();

		foreach($cases as $type => $accounts) {

			foreach($accounts as $class => [$before]) {

				$eGenericAccount = $read($type, $class);

				if($this->assertDecorPresent($eGenericAccount->notEmpty(), 'le '.$class.' au plan générique '.$type) === FALSE) {
					return;
				}

				// Sans build(), qui refuserait le texte vide : le plan livré le portait
				\company\GenericAccount::model()->update($eGenericAccount, ['vatClass' => $before]);

			}

		}

		$script = require LIME_DIRECTORY.'/accounting/company/migration/2026-12-29-comptes-sans-tva.php';

		$this->assertFalse($script->check(), 'le plan livré est à reprendre');

		ob_start();

		try {
			$script->run();
		} finally {
			ob_end_clean();
		}

		foreach($cases as $type => $accounts) {

			foreach($accounts as $class => [, $after]) {
				$this->assertEquals($after, $read($type, $class)['vatClass'], 'plan '.$type.' : le compte de TVA du '.$class);
			}

		}

		$this->assertTrue($script->check(), 'le script joué ne trouve plus rien');

		$scriptPersonnel = require LIME_DIRECTORY.'/accounting/company/migration/2026-12-12-plan-association-comptes-sans-tva.php';

		$this->assertTrue($scriptPersonnel->check(), 'le script qui détache les comptes de personnel laisse le 6475 relié : aucun des deux ne redevient à jouer');

	}

}
?>
