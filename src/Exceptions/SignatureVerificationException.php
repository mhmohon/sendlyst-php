<?php

namespace Sendlyst\Exceptions;

/** An inbound Sendlyst webhook failed signature or timestamp verification. */
class SignatureVerificationException extends SendlystException {}
