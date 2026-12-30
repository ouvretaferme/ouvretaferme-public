<?php
namespace proof;

/**
 * Les expéditeurs et les IBAN dont une personne a ignoré un relevé bancaire (`BankStatementLib::ignore()`) : les suivants
 * ne sont plus proposés à l'import. Une ligne tient quand le justificatif est supprimé.
 */
class StatementIgnoredLib extends StatementIgnoredCrud {

	/** Faux pour une structure qui n'ignore aucun relevé : aucun PDF n'a alors à être lu pour le savoir. */
	public static function hasAny(): bool {
		return StatementIgnored::model()->exists();
	}

	/** Celles de ces empreintes que la structure ignore. */
	public static function getBySenderIbans(array $senderIbans): array {

		if($senderIbans === []) {
			return [];
		}

		return StatementIgnored::model()
			->select(['senderIban'])
			->whereSenderIban('IN', $senderIbans)
			->getCollection()
			->getColumn('senderIban');

	}

	public static function createBySenderIban(string $senderIban): void {

		$eStatementIgnored = new StatementIgnored(['senderIban' => $senderIban]);

		StatementIgnored::model()
			->option('add-ignore')
			->insert($eStatementIgnored);

	}

	public static function deleteBySenderIbans(array $senderIbans): void {

		if($senderIbans === []) {
			return;
		}

		StatementIgnored::model()
			->whereSenderIban('IN', $senderIbans)
			->delete();

	}

}
?>
