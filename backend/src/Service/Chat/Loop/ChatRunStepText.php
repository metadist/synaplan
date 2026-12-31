<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What the opened step of an approved action, or of a web call a project
 * chat held back, tells its person, in the language of the run: a sentence,
 * or a label with the names it is about.
 * The model reads another text, in English and with what it has to do next
 * ({@see ChatToolResult::shownAs()}). A reason another system gave stays as
 * that system wrote it, in quotes.
 */
enum ChatRunStepText: string
{
    private const VALUE = '%value%';

    private const TEXTS = [
        'done' => [
            'en' => 'Done.',
            'de' => 'Erledigt.',
            'es' => 'Hecho.',
            'fr' => 'C\'est fait.',
            'tr' => 'Tamamlandı.',
        ],
        'failed' => [
            'en' => 'That did not work.',
            'de' => 'Das hat nicht geklappt.',
            'es' => 'No funcionó.',
            'fr' => 'Cela n\'a pas fonctionné.',
            'tr' => 'İşlem başarısız oldu.',
        ],
        'reason' => [
            'en' => 'Reason: “%value%”',
            'de' => 'Grund: „%value%“',
            'es' => 'Motivo: «%value%»',
            'fr' => 'Raison : « %value% »',
            'tr' => 'Neden: “%value%”',
        ],
        'target' => [
            'en' => 'Destination: %value%',
            'de' => 'Ziel: %value%',
            'es' => 'Destino: %value%',
            'fr' => 'Destination : %value%',
            'tr' => 'Hedef: %value%',
        ],
        'arrived' => [
            'en' => 'Arrived: %value%',
            'de' => 'Angekommen: %value%',
            'es' => 'Ha llegado: %value%',
            'fr' => 'Arrivé : %value%',
            'tr' => 'Ulaştı: %value%',
        ],
        'on_the_way' => [
            'en' => 'On the way: %value%',
            'de' => 'Unterwegs: %value%',
            'es' => 'En camino: %value%',
            'fr' => 'En cours d\'envoi : %value%',
            'tr' => 'Yolda: %value%',
        ],
        'not_done' => [
            'en' => 'Did not work: %value%',
            'de' => 'Nicht geklappt: %value%',
            'es' => 'No funcionó: %value%',
            'fr' => 'Échec : %value%',
            'tr' => 'Başarısız: %value%',
        ],
        'files' => [
            'en' => 'Files: %value%',
            'de' => 'Dateien: %value%',
            'es' => 'Archivos: %value%',
            'fr' => 'Fichiers : %value%',
            'tr' => 'Dosyalar: %value%',
        ],
        'mail_sent' => [
            'en' => 'Mail sent to %value%.',
            'de' => 'Mail an %value% gesendet.',
            'es' => 'Correo enviado a %value%.',
            'fr' => 'E-mail envoyé à %value%.',
            'tr' => 'E-posta gönderildi: %value%',
        ],
        'sender' => [
            'en' => 'Sent from: %value%',
            'de' => 'Gesendet über: %value%',
            'es' => 'Enviado desde: %value%',
            'fr' => 'Envoyé depuis : %value%',
            'tr' => 'Gönderen: %value%',
        ],
        'public_link' => [
            'en' => 'Public link to %value%:',
            'de' => 'Öffentlicher Link zu %value%:',
            'es' => 'Enlace público a %value%:',
            'fr' => 'Lien public vers %value% :',
            'tr' => '%value% için herkese açık bağlantı:',
        ],
        'valid_until' => [
            'en' => 'Valid until %value% UTC. Anyone with the link can download the file.',
            'de' => 'Gültig bis %value% UTC. Wer den Link hat, kann die Datei herunterladen.',
            'es' => 'Válido hasta %value% UTC. Cualquiera que tenga el enlace puede descargar el archivo.',
            'fr' => 'Valable jusqu\'au %value% UTC. Toute personne disposant du lien peut télécharger le fichier.',
            'tr' => 'Son geçerlilik: %value% UTC. Bağlantıya sahip olan herkes dosyayı indirebilir.',
        ],
        'in_calendar' => [
            'en' => 'Added to the calendar.',
            'de' => 'In den Kalender eingetragen.',
            'es' => 'Añadido al calendario.',
            'fr' => 'Ajouté au calendrier.',
            'tr' => 'Takvime eklendi.',
        ],
        'already_in_calendar' => [
            'en' => 'This was already in the calendar.',
            'de' => 'Das stand schon im Kalender.',
            'es' => 'Esto ya estaba en el calendario.',
            'fr' => 'C\'était déjà dans le calendrier.',
            'tr' => 'Bu zaten takvimdeydi.',
        ],
        'calendar_file' => [
            'en' => 'The calendar file is attached to the answer. You can import it yourself.',
            'de' => 'Die Kalenderdatei hängt an der Antwort. Du kannst sie selbst importieren.',
            'es' => 'El archivo de calendario está adjunto a la respuesta. Puedes importarlo tú.',
            'fr' => 'Le fichier de calendrier est joint à la réponse. Vous pouvez l\'importer vous-même.',
            'tr' => 'Takvim dosyası yanıta eklendi. Onu kendiniz içe aktarabilirsiniz.',
        ],
        'no_output' => [
            'en' => 'The script printed nothing and saved no file.',
            'de' => 'Das Skript hat nichts ausgegeben und keine Datei gespeichert.',
            'es' => 'El script no mostró nada y no guardó ningún archivo.',
            'fr' => 'Le script n\'a rien affiché et n\'a enregistré aucun fichier.',
            'tr' => 'Betik hiçbir çıktı vermedi ve dosya kaydetmedi.',
        ],
        'outcome_unknown' => [
            'en' => 'The work broke off during this action, and nobody knows whether it was carried out. Please check before you ask for it again.',
            'de' => 'Die Arbeit brach während dieser Aktion ab, und niemand weiß, ob sie ausgeführt wurde. Bitte prüfe das, bevor du noch einmal darum bittest.',
            'es' => 'El trabajo se interrumpió durante esta acción y no se sabe si llegó a realizarse. Compruébalo antes de volver a pedirla.',
            'fr' => 'Le travail s\'est interrompu pendant cette action et on ne sait pas si elle a été exécutée. Vérifiez-le avant de la redemander.',
            'tr' => 'Çalışma bu işlem sırasında kesildi ve işlemin yapılıp yapılmadığı bilinmiyor. Yeniden istemeden önce lütfen kontrol edin.',
        ],
        'details_lost' => [
            'en' => 'This action did not run: the details you approved can no longer be read in full. Please ask for it again.',
            'de' => 'Diese Aktion wurde nicht ausgeführt: Was du freigegeben hast, lässt sich nicht mehr vollständig lesen. Bitte noch einmal darum.',
            'es' => 'Esta acción no se ejecutó: los detalles que aprobaste ya no se pueden leer por completo. Vuelve a pedirla.',
            'fr' => 'Cette action n\'a pas été exécutée : les détails que vous avez approuvés ne peuvent plus être lus en entier. Veuillez la redemander.',
            'tr' => 'Bu işlem yapılmadı: onayladığınız ayrıntılar artık tam olarak okunamıyor. Lütfen yeniden isteyin.',
        ],
        'web_not_asked' => [
            'en' => 'The web was not searched: this chat belongs to a project and answers from its files. Turn on web search for a message to search the web.',
            'de' => 'Das Web wurde nicht durchsucht: Dieser Chat gehört zu einem Projekt und antwortet aus dessen Dateien. Für eine Suche im Web die Websuche für die Nachricht einschalten.',
            'es' => 'No se buscó en la web: este chat pertenece a un proyecto y responde con sus archivos. Activa la búsqueda web en un mensaje para buscar en la web.',
            'fr' => 'Le web n\'a pas été consulté : ce chat appartient à un projet et répond à partir de ses fichiers. Activez la recherche web pour un message afin de chercher sur le web.',
            'tr' => 'Web aranmadı: bu sohbet bir projeye ait ve projenin dosyalarından yanıt verir. Web\'de aramak için bir mesajda web aramasını açın.',
        ],
        'page_not_named' => [
            'en' => 'The page was not opened: a project chat opens a web page only when you wrote its address in the message, or with web search turned on for the message.',
            'de' => 'Die Seite wurde nicht geöffnet: Ein Projekt-Chat öffnet eine Webseite nur, wenn ihre Adresse in der Nachricht steht oder die Websuche für die Nachricht eingeschaltet ist.',
            'es' => 'La página no se abrió: un chat de proyecto solo abre una página web si escribiste su dirección en el mensaje o con la búsqueda web activada para el mensaje.',
            'fr' => 'La page n\'a pas été ouverte : un chat de projet n\'ouvre une page web que si vous avez écrit son adresse dans le message ou si la recherche web est activée pour le message.',
            'tr' => 'Sayfa açılmadı: proje sohbeti bir web sayfasını yalnızca adresini mesaja yazdıysanız veya mesaj için web araması açıksa açar.',
        ],
    ];

    case Done = 'done';
    case Failed = 'failed';
    case Reason = 'reason';
    case Target = 'target';
    case Arrived = 'arrived';
    case OnTheWay = 'on_the_way';
    case NotDone = 'not_done';
    case Files = 'files';
    case MailSent = 'mail_sent';
    case Sender = 'sender';
    case PublicLink = 'public_link';
    case ValidUntil = 'valid_until';
    case InCalendar = 'in_calendar';
    case AlreadyInCalendar = 'already_in_calendar';
    case CalendarFile = 'calendar_file';
    case NoOutput = 'no_output';
    case OutcomeUnknown = 'outcome_unknown';
    case DetailsLost = 'details_lost';
    case WebNotAsked = 'web_not_asked';
    case PageNotNamed = 'page_not_named';

    /** The text in a language, with what it names. */
    public function in(string $locale, string $value = ''): string
    {
        $texts = self::TEXTS[$this->value];

        return str_replace(self::VALUE, $value, $texts[strtolower(substr($locale, 0, 2))] ?? $texts['en']);
    }

    /**
     * The text with the names it is about, or nothing when there are none.
     *
     * @param list<string> $names
     */
    public function naming(string $locale, array $names): string
    {
        return [] === $names ? '' : $this->in($locale, implode(', ', $names));
    }
}
