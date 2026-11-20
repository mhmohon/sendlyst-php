<?php

namespace Sendlyst\Exceptions;

/** 5xx — thrown only after the client's own retries are exhausted. */
class ServerException extends SendlystException {}
