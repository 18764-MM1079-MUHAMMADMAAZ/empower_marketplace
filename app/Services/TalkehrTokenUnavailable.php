<?php

namespace App\Services;

use RuntimeException;

/** Marketplace couldn't get its talkEHR SSO token, so no talkEHR sign-in can be checked right now. */
class TalkehrTokenUnavailable extends RuntimeException {}
