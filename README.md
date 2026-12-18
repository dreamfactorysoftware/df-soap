# df-soap
DreamFactory SOAP Service

This is a service library for the DreamFactory platform containing a service for calling SOAP services.
This is an add on to the DreamFactory Core library and requires the [df-core repository] (http://github.com/dreamfactorysoftware/df-core).

This code is governed by a commercial license. To use it, you must follow the [terms of use](http://dreamfactory.com/termsofuse), refer to the LICENSE file.

## Turning off all scripting

With `DF_SCRIPTING_DISABLE=all` (or `true`, `1`, `yes`, `on`), a SOAP service:

- may not set the SoapClient options `typemap` and `classmap`, which name PHP functions and classes that handle
  message data;
- loads its WSDL from an http or https URL or from a file in `storage/wsdl` (given by its name, or by a path inside
  that folder).

Both are checked when the configuration is saved and when the service is used, and answer 503. With the setting unset,
or naming only some engines, SOAP services work as before.

## Overview

DreamFactory is a secure, self-hosted enterprise data access platform that provides governed API access to any data source, connecting enterprise applications and on-prem LLMs with role-based access and identity passthrough.
