<?php
new Page(function($data) {

		\structure\StructureLib::load($data, parameterName: 'id');

		$data->eStructure->validate('canWrite');

		$data->eAction = \toolbox\TreatmentLib::getAction($data->eStructure);

		// L'état du carnet voyage dans l'adresse, et le panneau « + Produit » le réémet pour rendre le carnet tel qu'il était.
		$data->year = INPUT('year', 'int', \Clock::year());

		$ePlant = \plant\PlantLib::getById(INPUT('plant'));
		$eTool = \work\ToolLib::getById(INPUT('tool'));

		if($ePlant->notEmpty()) {
			$ePlant->validateProperty('structure', $data->eStructure);
		}

		if($eTool->notEmpty()) {
			$eTool->validateProperty('structure', $data->eStructure);
		}

		$data->search = new Search([
			'plant' => $ePlant,
			'tool' => $eTool,
			'without' => INPUT('without', 'bool'),
			'missing' => INPUT('missing', 'bool'),
		]);

	})
	->get('/ferme/{id}/outils/traitement', function($data) {

		$data->years = \toolbox\TreatmentLib::getYears($data->eStructure, $data->eAction);

		[
			'cTask' => $data->cTask,
			'tasksByMonth' => $data->tasksByMonth,
			'cTaskWithout' => $data->cTaskWithout
		] = \toolbox\TreatmentLib::getBook($data->eStructure, $data->eAction, $data->year, $data->search);

		// La carte de reprise mène à la modification d'un matériel, que seul `work\Tool::canWrite()` ouvre.
		$data->eToolReprise = $data->eStructure->canManage() ? \toolbox\TreatmentLib::getToolReprise($data->eStructure, $data->eAction, $data->cTaskWithout) : new \work\Tool();

		// Sans produit, l'accueil présente le carnet, à moins qu'un matériel noté sur des traitements
		// puisse en devenir un : le carnet s'ouvre alors sur la carte qui le propose. Tous les liens du
		// carnet portent l'année, son bouton compris : une fois ouvert, il le reste, même vide.
		$data->start = (
			get_exists('year') === FALSE and
			\toolbox\TreatmentLib::hasProducts($data->eStructure) === FALSE and
			$data->eToolReprise->empty()
		);

		// Ce qui manque encore au registre, compté sur la tuile À compléter qui filtre le carnet (décidé le 2026-12-18, étendu au
		// jour, au produit, à la dose et à la surface le 2026-12-19).
		$data->missing = $data->start ? NULL : \toolbox\TreatmentLib::getExportMissing($data->eStructure, $data->cTask);
		treatmentFilterMissing($data);

		throw new ViewAction($data);

	})
	/**
	 * Le panneau « Nouvelle intervention » ouvert par « Saisir un traitement » (`origin=registre`). La structure
	 * n'y est validée qu'en membre : le droit du planning se garde ici. Une intervention neuve peut ouvrir une année
	 * comme compléter le carnet, donc le registre se recharge en entier.
	 */
	->post('doCreate', function($data) {

		if(new \series\Task(['structure' => $data->eStructure])->canCreate() === FALSE) {
			throw new NotAllowedAction();
		}

		$when = POST('when', fn($value) => Filter::check('week', $value)) ?? throw new NotExpectedAction('Invalid week');

		\planning\TaskCreateLib::createCollection($data->eStructure, $when, $_POST);

		throw new ReloadAction();

	})
	/**
	 * « Compléter » du carnet et « + Produit » d'une ligne, ou la coche d'un traitement incomplet au planning et dans
	 * sa série (`origin`), qui ne porte qu'un traitement à faire et la semaine où il se coche.
	 */
	->get('complete', function($data) {

		$data->cTaskSelected = \toolbox\TreatmentLib::getTasksByIds($data->eStructure, $data->eAction, GET('ids', 'array'));

		if($data->cTaskSelected->empty()) {
			throw new NotExpectedAction('No task');
		}

		$data->cTaskSelected->validate('canWrite');

		treatmentCompleteOrigin($data, GET('origin'), GET('week'), GET('series'));

		\toolbox\TreatmentLib::fillComplete($data->eStructure, $data->eAction, $data->cTaskSelected, $data->origin === 'day' ? NULL : $data->week);

		// Du carnet, le panneau propose aussi le lieu qui manque au registre ; la coche ne demande que ce qui fait passer à fait.
		if($data->origin === NULL) {
			\toolbox\TreatmentLib::fillPlaced($data->eStructure, $data->cTaskSelected);
		}

		$data->cTaskProduct = \toolbox\TreatmentLib::getTasksForProduct($data->cTaskSelected);
		$data->eTask = \toolbox\TreatmentLib::getProductTask($data->eStructure, $data->eAction, $data->cTaskSelected);

		throw new ViewAction($data);

	})
	/**
	 * Le produit et le traitement s'écrivent sur les traitements à qui il en manque un, ou sur tous quand aucun n'en
	 * manque ; le jour, sur chaque traitement fait à la semaine qui en reçoit un. Rien ne passe à fait ici : coché au
	 * planning ou dans sa série, le traitement complété se recoche par la réponse, avec le jour choisi, sur la voie
	 * qui contrôle la coche.
	 */
	->post('doComplete', function($data) {

		$data->cTaskSelected = \toolbox\TreatmentLib::getTasksByIds($data->eStructure, $data->eAction, POST('ids', 'array'));

		if($data->cTaskSelected->empty()) {
			throw new NotExpectedAction('No task');
		}

		$data->cTaskSelected->validate('canWrite');

		treatmentCompleteOrigin($data, POST('origin'), POST('week'), POST('series'));

		$days = POST('done', 'array');

		$fw = new FailWatch();

		\series\Task::model()->beginTransaction();

		// Un refus qui survient après une première écriture (le produit d'un traitement, puis le jour refusé d'un suivant)
		// défait la transaction entière. Avant toute écriture, elle se ferme sans rollBack(), qui défairait aussi celle
		// d'un appelant. `$written` passe à vrai avant chaque écriture, pour qu'une exception levée pendant celle-ci
		// défasse aussi la transaction.
		$written = FALSE;

		try {

			// Le statut et le jour fait se relisent sous verrou : c'est le statut, et non l'origine postée, qui dit si le jour
			// s'écrit ici, et un envoi simultané qui l'aurait déjà posé ne se fait pas écraser.
			$cTaskLocked = \series\Task::model()
				->select(['id', 'status', 'doneWeek', 'doneDate'])
				->whereId('IN', $data->cTaskSelected)
				->option('for-update')
				->getCollection(index: 'id');

			// Un produit pris dans le catalogue ou créé depuis la recherche devient un matériel à la
			// première écriture : les suivantes reçoivent ce matériel, sans quoi un produit créé le serait
			// une fois par traitement, et refusé en doublon dès le deuxième.
			$input = $_POST;

			$many = ($data->cTaskSelected->count() > 1);

			$cTaskProduct = \toolbox\TreatmentLib::getTasksForProduct($data->cTaskSelected);

			foreach($data->cTaskSelected as $eTask) {

				$eTask->merge($cTaskLocked[$eTask['id']]->extracts(['status', 'doneWeek', 'doneDate']));
				$eTask['structure'] = $data->eStructure;

				if($cTaskProduct->offsetExists($eTask['id'])) {

					$missing = $eTask->getDoneMissing();
					$productsStored = $eTask['products'];

					// Chaque traitement reçoit son propre complément, et seul le produit passe au suivant.
					$inputTask = $many ? \toolbox\TreatmentLib::getTreatmentInput($eTask, $input) : $input;

					$eTask->build(['products', 'treatment'], $inputTask);

					$fw->validate();

					// Le panneau ne retire jamais le produit d'un traitement : sans produit choisi, celui à qui il en manque
					// un est refusé, les autres gardent le leur et reçoivent la dose. La question se pose après le contrôle de
					// build(), dont un refus laisse les produits sans valeur.
					if($eTask['products'] === [] and $eTask['eToolNew']->empty() and $eTask['ePhytoNew']->empty()) {

						if(in_array('product', $missing, TRUE)) {
							\series\Task::fail('products.required', wrapper: 'products');
							$fw->validate();
						}

						// Un traitement qui porte déjà son produit de traitement le garde quand aucun n'est choisi, avec ce qu'il
						// porte d'autre, et reçoit la dose saisie.
						$eTask['products'] = $productsStored;

						$written = TRUE;
						\series\TaskLib::update($eTask, ['treatment']);

					} else {

						$written = TRUE;
						\series\TaskLib::update($eTask, ['products', 'treatment']);

						$input['products'] = $eTask['products'];

					}

				}

				$date = $days[$eTask['id']] ?? '';

				if(is_string($date) === FALSE) {
					throw new NotExpectedAction('Invalid day');
				}

				if($eTask->isDone()) {

					if($eTask['doneDate'] === NULL and $date !== '') {

						\series\TaskLib::checkDoneDate($date, $eTask['doneWeek']);

						$eTask->build(['done'], ['done' => ['date' => $date]]);

						$fw->validate();

						$written = TRUE;
						\series\TaskLib::update($eTask, ['doneWeek', 'doneDate']);

					}

				} else if($data->origin !== NULL and $data->origin !== 'day') {
					$data->doneDate = \series\TaskLib::checkDoneDate($date, $data->week);
				}

			}

		} catch(\Throwable $exception) {

			if($written) {
				\series\Task::model()->rollBack();
				throw $exception;
			}

			\series\Task::model()->commit();
			throw $exception;

		}

		\series\Task::model()->commit();

		// À la coche, ce qui est enregistré le reste, et ce qui manque encore se dit dans le panneau, sur son champ : le
		// panneau garde le jour choisi, que recocher rouvrirait sans lui. La surface d'une série ne se pose pas ici, mais
		// en la plaçant.
		if($data->origin !== NULL) {

			foreach(\series\TaskLib::getDoneIncomplete($data->cTaskSelected) as $eTask) {

				foreach($eTask->getDoneMissing() as $missing) {

					[$fail, $wrapper] = match($missing) {
						'product' => ['products.required', 'products'],
						'dose' => ['treatment.doseRequired', 'treatment'],
						'area' => $eTask['series']->empty() ? ['treatment.area', 'treatment'] : ['done.treatmentArea', 'area'],
					};

					\series\Task::fail($fail, wrapper: $wrapper);

				}

			}

			$fw->validate();

		}

		if($data->origin === NULL) {

			[
				'cTask' => $data->cTask,
				'tasksByMonth' => $data->tasksByMonth,
				'cTaskWithout' => $data->cTaskWithout
			] = \toolbox\TreatmentLib::getBook($data->eStructure, $data->eAction, $data->year, $data->search);

			$data->missing = \toolbox\TreatmentLib::getExportMissing($data->eStructure, $data->cTask);
			treatmentFilterMissing($data);

		}

		throw new ViewAction($data);

	})
	->get('downloadPdf', function($data) {

		$filename = \toolbox\TreatmentPdfUi::getFilename($data->year);
		$content = \main\PdfLib::build('/toolbox/treatment:getPdf?'.http_build_query(['id' => $data->eStructure['id']] + \toolbox\TreatmentUi::getState($data->year, $data->search)), $filename, footer: \main\PdfUi::getPagingFooter());

		if($content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($content, $filename);

	})
	->get('exportCsv', function($data) {

		$data->eStructure->validate('canManage');

		['cTask' => $cTask] = \toolbox\TreatmentLib::getBook($data->eStructure, $data->eAction, $data->year, $data->search);

		// Aucune ligne ne sort sans SIRET, sans mode de conduite ni sans point GPS (décidé le 2026-12-18) : l'erreur dit ce qui
		// manque, la tuile À compléter filtre le carnet sur les traitements qui en manquent, chacun avec son geste.
		// `getExportIncomplete()` remplit l'export des traitements.
		$missing = \toolbox\TreatmentLib::getExportIncomplete($data->eStructure, $cTask);

		if($missing !== NULL) {
			throw new FailAction('toolbox\\Treatment::export.incomplete', [$missing]);
		}

		$export = new \toolbox\TreatmentUi()->getExport($data->eStructure, $cTask);
		array_unshift($export, new \toolbox\TreatmentUi()->getExportHeader());

		throw new CsvAction($export, 'registre-phytosanitaire-'.$data->year.'.csv');

	})
	/**
	 * Les suggestions de l'omnibox du registre (`TreatmentUi::getOmnibox()`), sous la garde de la page : l'espèce parmi
	 * celles de la structure, le produit parmi ses produits de traitement.
	 */
	->post('query', function($data) {

		$data->query = POST('query');

		$data->searchPlant = fn(string $query) => \plant\PlantLib::getFromQuery($query, $data->eStructure, properties: ['id', 'name'])->makeArray(function(\plant\Plant $ePlant, &$key) {
			$key = $ePlant['id'];
			return $ePlant['name'];
		});

		$data->searchTool = fn(string $query) => \toolbox\TreatmentLib::getProductsByQuery($data->eStructure, $query)->makeArray(function(\work\Tool $eTool, &$key) {
			$key = $eTool['id'];
			return $eTool['name'];
		});

		throw new ViewAction($data);

	});

// Le PDF se rend par une seconde requête, celle du navigateur sans tête de `main\PdfLib::build()`,
// qui n'est connecté sous aucun compte : sa page est une adresse signée (`remote()`), hors du `Page`
// de l'écran dont la garde demande un membre. L'espèce et le produit de la recherche se bornent
// donc ici à la structure, sans compter sur le contrôle que `downloadPdf` a fait avant de réémettre.
new \structure\StructurePage()
	->remote('getPdf', 'selling', function($data) {

		\structure\StructureLib::connectDatabase($data->e);

		$data->eAction = \toolbox\TreatmentLib::getAction($data->e);
		$data->year = GET('year', 'int');

		$ePlant = \plant\PlantLib::getById(GET('plant'));
		$eTool = \work\ToolLib::getById(GET('tool'));

		if($ePlant->notEmpty()) {
			$ePlant->validateProperty('structure', $data->e);
		}

		if($eTool->notEmpty()) {
			$eTool->validateProperty('structure', $data->e);
		}

		[
			'cTask' => $data->cTask,
			'cTaskWithout' => $data->cTaskWithout
		] = \toolbox\TreatmentLib::getBook($data->e, $data->eAction, $data->year, new Search([
			'plant' => $ePlant,
			'tool' => $eTool,
		]));

		$data->tasksByMonth = \toolbox\TreatmentLib::getRegister($data->cTask);

		throw new ViewAction($data);

	});

/**
 * D'où vient le panneau : du carnet (`NULL`), ou de la coche d'un traitement à faire, au planning (`week`, `day`) ou dans
 * sa série (`series`, `$series` la série dont la fiche est ouverte, vide hors d'elle). La coche ne porte qu'un traitement,
 * et la semaine où elle le fait.
 */
function treatmentCompleteOrigin(\stdClass $data, ?string $origin, ?string $week, ?string $series): void {

	$data->origin = match($origin) {
		NULL, '' => NULL,
		'week', 'day', 'series' => $origin,
		default => throw new NotExpectedAction('Invalid origin')
	};

	$data->doneDate = NULL;

	if($data->origin === NULL) {
		$data->week = NULL;
		$data->eSeries = new \series\Series();
		return;
	}

	if(
		$data->cTaskSelected->count() > 1 or
		Filter::check('week', $week) === FALSE
	) {
		throw new NotExpectedAction('Invalid check');
	}

	$data->week = $week;

	$data->eSeries = ($data->origin === 'series') ? \series\SeriesLib::getById($series) : new \series\Series();

	if($data->eSeries->notEmpty()) {
		$data->eSeries->validateProperty('structure', $data->eStructure);
	}

}

/**
 * Le filtre « À compléter » ne garde que les traitements à qui il manque une information du registre. Il
 * tombe quand plus rien ne manque, ou pour qui ne peut pas compléter : le carnet s'affiche alors en entier.
 */
function treatmentFilterMissing(\stdClass $data): void {

	if($data->missing === NULL) {
		$data->search->set('missing', FALSE);
	} else if($data->search->get('missing')) {
		$data->tasksByMonth = \toolbox\TreatmentLib::filterMissing($data->tasksByMonth);
	}

}
?>
