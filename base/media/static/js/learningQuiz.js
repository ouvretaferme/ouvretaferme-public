// L'image d'une question ou d'un choix de quiz (`LearningQuizUi::getHashCamera()`), un type sans champ d'élément.
class MediaLearningQuiz extends MediaHash {

	type = 'learning-quiz';

}

Media.classes['learning-quiz'] = MediaLearningQuiz;
