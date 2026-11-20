<?php

namespace Sendlyst\Exceptions;

/** HTTP 404: Sendlyst does not know the requested record (for example an unknown external_id). */
class NotFoundException extends SendlystException {}
