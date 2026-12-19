# Social Media Content

Generate social media posts for one or more domains and tracks.

## Workflow

Uses the `social_media` workflow with a minimum of 50 words per piece.

## Track Types

| Type | Workflow | Min Words |
|---|---|---|
| `social` | `social_media` | 50 |

## Example

```json
{
  "command": "pnc:agent:data:creation",
  "config": {
    "title": "Product Launch Post",
    "description": "[CONTEXT]: Announce our new API. Exciting tone, mention key features.",
    "categories": "API, Launch",
    "domains": {
      "twitter.com": {
        "main": {
          "context": "Write an exciting thread about our new API features.",
          "content_tracks": {
            "config": {
              "type": "social",
              "workflow": "social_media",
              "template": "social",
              "track": "social_media",
              "lang": "en"
            }
          }
        }
      }
    }
  }
}
