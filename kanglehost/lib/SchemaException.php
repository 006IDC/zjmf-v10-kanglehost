<?php
namespace server\kanglehost\lib;

/** Safe administrator-facing migration failure; never contains SQL or row values. */
class SchemaException extends \RuntimeException {}
