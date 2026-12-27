Built-in Tools
==============

The Agent component ships with a collection of ready-made tool bridges that can be added to any agent.
Each bridge is a separate Composer package and provides one or more tools registered via the :class:`Symfony\\AI\\Agent\\Toolbox\\Attribute\\AsTool` attribute -
except for the MCP bridge, which discovers its tools from a remote server at runtime.

.. tip::

    All built-in tools can be used together with the :class:`Symfony\\AI\\Agent\\Toolbox\\FaultTolerantToolbox` decorator
    to handle errors gracefully instead of letting them propagate to the agent loop.

Web Search & Content
--------------------

Brave Search
~~~~~~~~~~~~

Searches the web using the `Brave Search API`_.

.. code-block:: terminal

    $ composer require symfony/ai-brave-tool

`Brave Search Example`_

SerpApi
~~~~~~~

Searches the web via Google through the `SerpApi`_ service.

.. code-block:: terminal

    $ composer require symfony/ai-serp-api-tool

`SerpApi Example`_

Tavily
~~~~~~

Searches the web and extracts content using the `Tavily`_ AI search service.

.. code-block:: terminal

    $ composer require symfony/ai-tavily-tool

`Tavily Example`_

Scraper
~~~~~~~

Loads the visible text and title of a webpage. No API key required.

.. code-block:: terminal

    $ composer require symfony/ai-scraper-tool

Without an HTTP client, the tool creates one that cannot reach private networks, like ``127.0.0.1``
or ``10.0.0.0/8``, and that stops a request after 30 seconds. Pages larger than ``maxReadSize``
(10 MiB by default) are rejected.

.. caution::

    A client you pass to the tool, like the ``http_client`` service that autowiring injects in a
    Symfony application, is used as is and reaches every address the server can reach. Unless the
    agent must read pages of your internal network, wrap it in
    :class:`Symfony\\Component\\HttpClient\\NoPrivateNetworkHttpClient`::

        use Symfony\AI\Agent\Bridge\Scraper\Scraper;
        use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

        $scraper = new Scraper(new NoPrivateNetworkHttpClient($httpClient));

Firecrawl
~~~~~~~~~

Searches the web and scrapes, crawls, and maps websites using the `Firecrawl`_ service.

.. code-block:: terminal

    $ composer require symfony/ai-firecrawl-tool

`Firecrawl Search Example`_ | `Firecrawl Scrape Example`_ | `Firecrawl Crawl Example`_ | `Firecrawl Map Example`_

Keenable
~~~~~~~~

Searches the web and fetches pages as markdown using the `Keenable`_ service. An API key is optional.

.. code-block:: terminal

    $ composer require symfony/ai-keenable-tool

Without an API key, the tools use the public endpoints of Keenable, which are limited per IP address
and identify your application by its title. With an API key, the limits and the balance of your
organization apply::

    use Symfony\AI\Agent\Bridge\Keenable\Keenable;

    // public endpoints
    $keenable = new Keenable($httpClient, appTitle: 'My App');

    // with API key
    $keenable = new Keenable($httpClient, $apiKey);

By default, a search snippet has up to 1,000 characters and a fetched page up to 20,000. The model can
fetch up to 10 pages with one tool call, so lower the limit per page if the result gets too large for
its context.

Use the ``searchOptions`` and ``fetchOptions`` arguments to change these limits or to set other
parameters of the `Keenable Search API`_ and the `Keenable Fetch API`_. They are merged into the
defaults, so the limits stay in place unless you change them::

    $keenable = new Keenable(
        $httpClient,
        $apiKey,
        searchOptions: ['site' => 'symfony.com', 'snippet_max_length' => 500],
        fetchOptions: ['content' => ['max_chars' => 5000], 'retrieval' => ['max_age_hours' => 24]],
    );

`Keenable Example`_

Wikipedia
~~~~~~~~~

Searches Wikipedia and retrieves article content. No API key required.

.. code-block:: terminal

    $ composer require symfony/ai-wikipedia-tool

`Wikipedia Example`_

Ollama Web Tools
~~~~~~~~~~~~~~~~

Performs web searches and fetches webpage content via `Ollama`_'s built-in search capabilities.

.. code-block:: terminal

    $ composer require symfony/ai-ollama-tool

`Ollama Web Search Example`_ | `Ollama Webpage Fetch Example`_

Location & Maps
---------------

Mapbox
~~~~~~

Converts addresses to coordinates (geocoding) and coordinates to addresses (reverse geocoding)
using the `Mapbox Geocoding API`_.

.. code-block:: terminal

    $ composer require symfony/ai-mapbox-tool

`Mapbox Geocode Example`_ | `Mapbox Reverse Geocode Example`_

Weather
-------

OpenMeteo
~~~~~~~~~

Returns current weather and forecasts using the free `Open-Meteo API`_. No API key required.

.. code-block:: terminal

    $ composer require symfony/ai-open-meteo-tool

`Weather Example`_

Video
-----

YouTube Transcriber
~~~~~~~~~~~~~~~~~~~

Retrieves the transcript of a YouTube video. No API key required.

.. code-block:: terminal

    $ composer require symfony/ai-youtube-tool

`YouTube Transcriber Example`_

Filesystem
----------

Filesystem
~~~~~~~~~~

Provides sandboxed file operations for the agent. Supports reading, writing, listing, and managing files
within a defined base path. It is meant for local agents, like CLI or coding assistants, that work on
files of the person running them. In a web application, prefer tools that are specific to your domain.

.. code-block:: terminal

    $ composer require symfony/ai-filesystem-tool

.. caution::

    Always restrict the ``basePath`` to a directory the agent is allowed to access.
    The ``allowDelete`` option is disabled by default for safety.

    Never use a directory that a web server serves as ``basePath``. The tool denies common
    executable extensions like ``php`` or ``phtml`` by default, but a list of denied extensions can
    never cover every web server configuration. To limit the files the agent can write, set
    ``allowedExtensions`` to the extensions it needs, e.g. ``['txt', 'md', 'json']``. Files without
    an extension, like ``Makefile`` or ``bin/console``, are then denied too, reads included.

Date & Time
-----------

Clock
~~~~~

Returns the current date and time. Compatible with `Symfony Clock`_. No API key required.

.. code-block:: terminal

    $ composer require symfony/ai-clock-tool

`Clock Example`_

Model Context Protocol
----------------------

MCP
~~~

Exposes the tools a remote `Model Context Protocol`_ server advertises. The server decides which tools
it offers, and each reaches the model prefixed with the server name, e.g. ``filesystem_read_file``.

.. code-block:: terminal

    $ composer require symfony/ai-mcp-tool

Reach the server through a toolset and hand it to the toolbox::

    use Mcp\Client\Client;
    use Mcp\Client\Transport\StdioTransport;
    use Symfony\AI\Agent\Agent;
    use Symfony\AI\Agent\Bridge\Mcp\ClientToolset;
    use Symfony\AI\Agent\Bridge\Mcp\McpToolbox;

    $toolset = new ClientToolset(
        'filesystem',
        Client::builder()->build(),
        new StdioTransport('npx', ['-y', '@modelcontextprotocol/server-filesystem', '/tmp']),
    );

    $agent = new Agent($platform, 'gpt-4o-mini', toolbox: new McpToolbox($toolset));

To offer them next to local tools, put both toolboxes behind a
:class:`Symfony\\AI\\Agent\\Toolbox\\ChainToolbox`. A server that cannot be reached contributes no
tools and is asked again after ``retryAfter`` seconds (60 by default). The failure is only logged as an
error, and the toolbox discards it unless you pass a PSR-3 logger as its third argument. Pass one to
find out why a toolbox offers fewer tools than expected.

The tool list is fetched on first use and kept. Call ``reset()`` on the toolbox to fetch it again on
the next use, e.g. between the messages of a long-running worker. In a Symfony application the bundle
tags the toolbox with ``kernel.reset``, so this happens after every request and message.

`MCP Example`_

.. note::

    In a Symfony application, configure the connection with the MCP bundle and reference it with
    an ``mcp_server`` tool entry, see :doc:`/bundles/ai-bundle`.

Retrieval Augmented Generation
------------------------------

SimilaritySearch
~~~~~~~~~~~~~~~~

Performs a similarity search against the :doc:`/components/store` to enable RAG (Retrieval Augmented Generation).
Requires a vectorizer and a configured vector store.

.. code-block:: terminal

    $ composer require symfony/ai-similarity-search-tool

See :doc:`/components/agent` for a full RAG integration example.

.. _`Brave Search API`: https://brave.com/search/api/
.. _`Brave Search Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/brave.php
.. _`SerpApi`: https://serpapi.com/
.. _`SerpApi Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/serpapi.php
.. _`Tavily`: https://tavily.com/
.. _`Tavily Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/tavily.php
.. _`Firecrawl`: https://www.firecrawl.dev/
.. _`Firecrawl Search Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/firecrawl-search.php
.. _`Firecrawl Scrape Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/firecrawl-scrape.php
.. _`Firecrawl Crawl Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/firecrawl-crawl.php
.. _`Firecrawl Map Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/firecrawl-map.php
.. _`Keenable`: https://keenable.ai/
.. _`Keenable Search API`: https://docs.keenable.ai/api-reference/search
.. _`Keenable Fetch API`: https://docs.keenable.ai/api-reference/fetch-post
.. _`Keenable Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/keenable.php
.. _`Mapbox Geocoding API`: https://docs.mapbox.com/api/search/geocoding/
.. _`Mapbox Geocode Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/mapbox-geocode.php
.. _`Mapbox Reverse Geocode Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/mapbox-reverse-geocode.php
.. _`Open-Meteo API`: https://open-meteo.com/
.. _`Weather Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/weather-event.php
.. _`Wikipedia Example`: https://github.com/symfony/ai/blob/main/examples/openai/toolcall-stream.php
.. _`YouTube Transcriber Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/youtube.php
.. _`Ollama`: https://ollama.com/
.. _`Ollama Web Search Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/ollama-web-search.php
.. _`Ollama Webpage Fetch Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/ollama-webpage-fetch.php
.. _`Clock Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/clock.php
.. _`Model Context Protocol`: https://modelcontextprotocol.io
.. _`MCP Example`: https://github.com/symfony/ai/blob/main/examples/toolbox/mcp.php
.. _`Symfony Clock`: https://symfony.com/doc/current/components/clock.html
