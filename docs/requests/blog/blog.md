# Blog Post Content

Generate blog articles for one or more domains and tracks.

## Workflow

Uses the `blog_post` workflow with a minimum of 300 words per piece.

## Track Types

| Type | Workflow | Min Words |
|---|---|---|
| `blog_post` | `blog_post` | 300 |

## Example

```json
{
  "command": "pnc:agent:data:creation",
  "config": {
    "title": "Getting Started with Docker",
    "description": "[CONTEXT]: Beginner-friendly guide to Docker. Include setup steps and first container example.",
    "categories": "DevOps, Docker",
    "domains": {
      "blog.example.com": {
        "main": {
          "context": "Beginner-friendly tone. Include screenshots and commands.",
          "content_tracks": {
            "config": {
              "type": "blog_post",
              "workflow": "blog_post",
              "template": "blog_post",
              "track": "blog_post",
              "lang": "en"
            }
          }
        }
      }
    }
  }
}
