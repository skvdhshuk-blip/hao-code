<?php

namespace HaoCode\Contracts;

/**
 * A tool whose definition is not advertised until it is discovered.
 *
 * ToolSearch reveals matching names for the rest of the run, so a large MCP
 * catalog does not put every schema in every request.
 */
interface DeferredToolInterface
{
}
