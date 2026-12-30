<?php
/**
 * Les sous-groupes d'un groupe. Un administrateur peut les désactiver pendant qu'un autre en tient l'écran
 * ouvert : chaque geste le dit alors, une fois le droit vérifié.
 */
$validateFeature = function(\structure\Structure $eStructure): void {

	if($eStructure->validate('canManage')->acceptCommunityFeature('hasCommunitySections') === FALSE) {
		throw new FailAction('structure\Section::disabled');
	}

};

new \structure\SectionPage(function($data) {

		\user\ConnectionLib::checkLogged();

	})
	->getCreateElement(function($data) use($validateFeature) {

		$data->eStructure = \structure\StructureLib::getById(INPUT('structure'));

		$validateFeature($data->eStructure);

		return new \structure\Section([
			'structure' => $data->eStructure
		]);

	})
	->create()
	->doCreate(fn($data) => throw new ReloadAction('structure', 'Section::created'))
	->applyElement(function($data, \structure\Section $eSection) use($validateFeature) {

		// Le groupe arrive fantôme de getById() : le sous-groupe ne charge que son id. Les écrans
		// en veulent le nom, et acceptWrite() son type.
		$data->eStructure = \structure\StructureLib::getById($eSection['structure']);
		$eSection['structure'] = $data->eStructure;

		$validateFeature($data->eStructure);

	})
	->update()
	->doUpdate(fn($data) => throw new ReloadAction('structure', 'Section::updated'))
	->doUpdateProperties('doUpdateStatus', ['status'], fn($data) => throw new ReloadAction('structure', 'Section::updated'))
	->update(function($data) {

		$data->cMemberStructure = \structure\MemberLib::getByStructure($data->eStructure, index: ['id']);

		$data->e['cMemberStructure'] = $data->cMemberStructure;
		$data->e['ccStructure'] = \structure\AffiliationLib::groupStructuresByUser(\structure\AffiliationLib::getByCommunity($data->eStructure));

		\structure\SectionLib::fillUsers(
			new \Collection([$data->e]),
			\structure\MemberLib::getUsersByStructure($data->eStructure)
		);

		throw new ViewAction($data);

	}, page: 'compose')
	->doUpdateProperties('doCompose', ['users'], fn($data) => throw new ReloadAction('structure', 'Section::updated'))
	->doDelete(fn($data) => throw new ReloadAction('structure', 'Section::deleted'));

?>
