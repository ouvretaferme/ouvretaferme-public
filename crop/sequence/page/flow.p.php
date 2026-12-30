<?php
$do = function($data) {

	$data->cFlow = \sequence\FlowLib::getBySequence($data->eSequence);
	$data->events = \sequence\FlowLib::reorder($data->eSequence, $data->cFlow);

	throw new ViewAction($data);

};

new \sequence\FlowPage(function($data) {

		\structure\StructureLib::load($data)->validate('acceptSequence');

		$data->eSequence = \sequence\SequenceLib::getById(INPUT('sequence', '?int'))
			->validate('canWrite')
			->validateProperty('structure', $data->eStructure);

		$data->cAction = \work\ActionLib::getByStructure($data->eSequence['structure'], category: CATEGORIE_CULTURE);

	})
	->create(function($data) {

		$data->cFlowImplantation = \sequence\FlowLib::getImplantations($data->eSequence);

		throw new ViewAction($data);

	})
	->getCreateElement(function($data) {

		$e = new \sequence\Flow([
			'sequence' => $data->eSequence,
			'structure' => $data->eSequence['structure']
		]);

		return $e;

	})
	->doCreate(fn() => throw new ReloadAction());

new \sequence\FlowPage(fn($data) => \structure\StructureLib::load($data)->validate('acceptSequence'))
	->getElement(fn($data) => \sequence\FlowLib::getById(INPUT('id', 'int'))->validateProperty('structure', $data->eStructure))
	->applyElement(function($data, \sequence\Flow $e) {

		$e['sequence'] = \sequence\SequenceLib::getById($e['sequence'])->validate('canWrite');

		$data->eSequence = $e['sequence'];

	})
	->update(function($data) {

		$data->e['hasMethods'] = \work\MethodLib::getForWork($data->e['sequence']['structure'], $data->e['action']);
		$data->e['hasTools'] = \work\ToolLib::getForWork($data->e['sequence']['structure'], $data->e['action'], \work\ToolLib::getLaid($data->e));
		$data->e['hasProducts'] = \work\ToolLib::getProductsForWork($data->e['sequence']['structure'], $data->e['action'], $data->e['products']);

		\sequence\FlowLib::fillRemovable($data->e, $data->eSequence, \sequence\FlowLib::getRank($data->e), $data->e);

		$data->cAction = \work\ActionLib::getByStructure($data->e['sequence']['structure'], category: CATEGORIE_CULTURE);
		$data->cFlowImplantation = \sequence\FlowLib::getImplantations($data->eSequence, $data->e);

		throw new ViewAction($data);

	})
	->doUpdate($do)
	->write('doPosition', function($data) {

		$fw = new FailWatch();

		\sequence\FlowLib::updatePosition($data->e['sequence'], POST('positions', 'json', []));

		$fw->validate();

		throw new ReloadAction();

	})
	->write('doIncrementWeek', function($data) use($do) {

		$increment = POST('increment', 'int');
		\sequence\FlowLib::incrementWeek($data->e, $increment);

		$do($data);

	})
	->write('doIncrementWeekPlan', function($data) {

		$fw = new FailWatch();

		$increment = POST('increment', 'int');

		if(abs($increment) > \sequence\SequenceSetting::SHIFT_MAX) {
			\Fail::log('Flow::increment.check');
		} else if(POST('mode', ['only', 'following'], 'only') === 'following') {
			\sequence\FlowLib::incrementWeekFollowing($data->e, $increment);
		} else {
			\sequence\FlowLib::incrementWeek($data->e, $increment);
		}

		$fw->validate();

		throw new ReloadAction();

	})
	->write('doIncrementWeekBound', function($data) {

		$fw = new FailWatch();

		$increment = POST('increment', 'int');

		if(abs($increment) > \sequence\SequenceSetting::SHIFT_MAX) {
			\Fail::log('Flow::increment.check');
		} else {
			\sequence\FlowLib::incrementWeekBound($data->e, POST('bound', ['start', 'stop']), $increment);
		}

		$fw->validate();

		throw new ReloadAction();

	})
	->doDelete($do);

new Page()
	->post('getFields', function($data) {

		$eStructure = \structure\StructureLib::getById(POST('structure'))->validate('canWrite', 'acceptSequence');

		\structure\StructureLib::connectDatabase($eStructure);

		$eAction = \work\ActionLib::getById(POST('action'))
			->validate('canRead')
			->validateProperty('structure', $eStructure);

		// Le formulaire « Modifier » poste l'itinéraire : revenir à son action retrouve ce qu'il porte
		// en base, que les champs redessinés pour une autre action n'ont pas gardé.
		$eFlowSaved = \sequence\FlowLib::getById(POST('id'));

		if($eFlowSaved->notEmpty()) {
			$eFlowSaved
				->validate('canWrite')
				->validateProperty('structure', $eStructure);
		}

		$eSequence = \sequence\SequenceLib::getById($eFlowSaved->empty() ? POST('sequence', '?int') : $eFlowSaved['sequence'])
			->validate('canWrite')
			->validateProperty('structure', $eStructure);

		$uses = $eFlowSaved->empty() ? [] : \work\ToolLib::getUses($eFlowSaved);

		if($eFlowSaved->notEmpty() and $eFlowSaved['action']->is($eAction)) {
			$values = $eFlowSaved->extracts(['products', 'methods']);
		} else {

			$values = ['products' => [], 'methods' => []];

			// Ce que l'intervention retire ne dépend pas de son action : le matériel à retirer reste coché
			$uses = \work\ToolLib::filterUsesRemoved($uses);

		}

		$data->eFlow = new \sequence\Flow([
			'structure' => $eStructure,
			'sequence' => new \sequence\Sequence([
				'structure' => $eStructure
			]),
			'action' => $eAction,
			'toolsUses' => $uses,
			'cProduct?' => fn() => \work\ToolLib::askCollection($values['products'], $eStructure),
			'hasProducts' => \work\ToolLib::getProductsForWork($eStructure, $eAction, $values['products']),
			'cMethod?' => fn() => \work\MethodLib::askCollection($values['methods'], $eStructure),
			'hasMethods' => \work\MethodLib::getForWork($eStructure, $eAction)
		] + $values);

		\work\ToolLib::applyUses($data->eFlow, $uses);

		$data->eFlow['cTool?'] = fn() => \work\ToolLib::askCollection($data->eFlow['tools'], $eStructure);
		$data->eFlow['hasTools'] = \work\ToolLib::getForWork($eStructure, $eAction, \work\ToolLib::getLaid($data->eFlow));

		// La place de l'intervention dans l'itinéraire, comme la lit `getRank()`
		$week = POST('week', '?int');
		$rank = ($week === NULL) ? NULL : [POST('season', '?int') ?? 0, POST('year', '?int') ?? 0, $week];

		\sequence\FlowLib::fillRemovable($data->eFlow, $eSequence, $rank, $eFlowSaved);

		throw new \ViewAction($data);

	});


(new Page(function($data) {

		\structure\StructureLib::load($data)->validate('acceptSequence');

		$data->c = \sequence\FlowLib::getByIds(REQUEST('ids', 'array'), properties: \sequence\Flow::getSelection() + [
			'sequence' => ['cycle'],
			'plant' => ['name']
		]);

		\sequence\Flow::validateBatch($data->c);

		$data->c->validateProperty('structure', $data->eStructure);

	}))
	->get('incrementWeekCollection', function($data) {

		throw new ViewAction($data);

	})
	->post('doIncrementWeekCollection', function($data) {

		$fw = new FailWatch();

		$increment = POST('increment', 'int');

		if(abs($increment) > \sequence\SequenceSetting::SHIFT_MAX) {
			\Fail::log('Flow::increment.check');
		} else {
			\sequence\FlowLib::incrementWeekCollection($data->c, $increment);
		}

		$fw->validate();

		throw new ReloadAction();

	})
	->post('doDeleteCollection', function($data) {

		\sequence\FlowLib::deleteCollection($data->c);

		throw new ReloadAction();

	});
?>
