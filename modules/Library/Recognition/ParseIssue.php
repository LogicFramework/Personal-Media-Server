<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

/**
 * Why a name was not recognized, or why the result deserves less confidence (REC-05).
 */
enum ParseIssue: string
{
    case SeasonAssumed   = 'season_assumed';
    case MissingTitle    = 'missing_title';
    case MissingEpisode  = 'missing_episode';
    case DateBased       = 'date_based';
    case AmbiguousSeason = 'ambiguous_season';
    case TooManyEpisodes = 'too_many_episodes';
    case ParserError     = 'parser_error';
}
