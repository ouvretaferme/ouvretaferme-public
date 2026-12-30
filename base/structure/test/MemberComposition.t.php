<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Le choix entre les compositions et leurs ingrédients, sur les analyses de ventes, est une préférence de chaque
 * membre : elle s'enregistre pour soi, administrateur ou non, et jamais pour un autre.
 *
 * Décor : la ferme F1 et ses comptes `planning` et `admin`. Isolation : une transaction par méthode.
 *
 * Lancement : dev/test package=structure file=MemberComposition
 */
class MemberCompositionTest extends \dev\TransactionTest {

	use PageReplayFixture;

	const EMAIL_PLANNING = 'decor.f1.planning@example.org';
	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return Member::model();
	}

	public function testEachMemberSetsTheirOwn(): void {

		$eUser = \user\UserLib::getByEmail(self::EMAIL_PLANNING);
		$eMember = $this->getMemberByEmail(self::EMAIL_PLANNING);
		$eMemberAdmin = $this->getMemberByEmail(self::EMAIL_ADMIN);

		Member::model()
			->whereId('IN', [$eMember['id'], $eMemberAdmin['id']])
			->update(['viewAnalyzeComposition' => Member::COMPOSITION]);

		$this->choose($eMember, $eUser);
		$this->assertEquals(Member::INGREDIENT, $this->getComposition($eMember), 'un membre qui n\'administre pas enregistre sa préférence');

		$this->choose($eMemberAdmin, $eUser);
		$this->assertEquals(Member::COMPOSITION, $this->getComposition($eMemberAdmin), 'mais pas celle d\'un autre');

	}

	private function choose(Member $eMember, \user\User $eUser): void {

		$this->replayPage('structure/member', '/@module/structure/Member/doQuick', 'POST', $eUser, [
			'id' => (string)$eMember['id'],
			'property' => 'viewAnalyzeComposition',
			'viewAnalyzeComposition' => Member::INGREDIENT
		]);

	}

	private function getMemberByEmail(string $email): Member {

		return Member::model()
			->select(['id'])
			->whereStructure(FixtureLib::F1)
			->whereUser(\user\UserLib::getByEmail($email))
			->get();

	}

	private function getComposition(Member $eMember): string {

		return Member::model()
			->whereId($eMember)
			->getValue('viewAnalyzeComposition');

	}

}
?>
