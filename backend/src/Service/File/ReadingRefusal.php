<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * What a request to read a file again, or to make it searchable, is answered
 * with when nothing is read: the sentence, the kind the route turns into its
 * status, and the code the app says in the person's language.
 */
final class ReadingRefusal
{
    public const ALREADY_READING = ['success' => false, 'error' => 'The file is still being read.', 'errorType' => 'already_reading', 'code' => 'already_reading'];
    public const NOT_EXTRACTABLE = ['success' => false, 'error' => 'This file type is stored as-is and cannot be extracted.', 'errorType' => 'not_extractable'];
    public const FILE_MISSING = ['success' => false, 'error' => 'File not found on disk', 'errorType' => 'not_found', 'code' => FileFailure::FILE_MISSING];
    /**
     * A document that waits for its first text ({@see FileFailure::isEmptyDocument()}).
     * Reading it again finds nothing, and a read that finds nothing would take
     * its place in the search from it: the first text saved in the office
     * editor is searchable because the file is still in that state.
     */
    public const NOTHING_WRITTEN = ['success' => false, 'error' => 'Nothing is written in this document yet.', 'errorType' => 'empty_content', 'code' => FileFailure::EMPTY_DOCUMENT];
}
