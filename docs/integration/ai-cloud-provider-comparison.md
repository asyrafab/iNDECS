# Interim cloud LLM provider comparison (AMIRA, Jan–Jul 2027)

Prepared 2026-12-06 for management, under [ADR-449](../adr/ADR-449-ai-services-server-and-interim-cloud.md).
Facts are taken from official provider pages on that date (sources below). Prices change; reconfirm before
procurement. All four work behind the LiteLLM gateway and support JSON-schema output.

## Key finding

**None of the four major providers runs model inference inside Malaysia.** AWS and Azure have Malaysian
regions, but their AI models are not served from them. The choice is between:

- **processing kept in a named nearby country** (Singapore), which costs the most;
- **processing kept within Asia Pacific**, which costs mid-range;
- **global routing**, which costs the least, about a tenth of the Singapore option.

## Comparison

Workload assumed: 300 active users × 10 messages × 22 working days = 66,000 messages a month, about
6,000 input and 400 output tokens each (396 M input, 26.4 M output tokens). No prompt caching assumed.

| Option | Where processing happens | Retention / training | Small-model price (USD per 1 M tokens, in / out) | Est. per month |
|---|---|---|---|---|
| Google Vertex AI, Gemini 3.5 Flash, Singapore region | **Singapore, guaranteed** | No training; zero retention when caching is turned off | 1.65 / 9.90 | **≈ USD 915** |
| Azure OpenAI, gpt-5.4-mini, Data Zone APAC | **Within Asia Pacific** | No training; abuse-monitoring data may be kept for review; Microsoft DPA | 0.90 / 5.40 | **≈ USD 499** |
| Azure OpenAI, gpt-5.4-mini, Global | Any Azure region | As above | 0.75 / 4.50 | ≈ USD 416 |
| Google Vertex AI, Gemini 3.1 Flash-Lite, Global | Any Google region | As above | 0.25 / 1.50 | ≈ USD 139 |
| Anthropic API, Claude Haiku 5.5 | Global or US; stored data in the US | No training; not stored by default; zero retention by agreement | 0.10 / 0.50 | **≈ USD 53** |
| AWS Bedrock, Claude Haiku 5.5, Global routing | Any AWS region | Not shared with model provider; account-wide zero retention available | not verified (likely ≈ Anthropic's) | ≈ USD 53 (unverified) |

## Points for the decision

1. **Residency vs cost.** If the policy requires processing in a named country, only Vertex AI in Singapore
   (Gemini 3.5 Flash) qualifies, at roughly USD 915 a month. If Asia Pacific is acceptable, Azure Data
   Zone APAC is about USD 499. If global processing is acceptable with the reduced, name-free context
   (design §6), the cheapest options are about USD 53–139.
2. **Data sent is minimised.** During the cloud period AMIRA sends no name, email, address or other drafts:
   only a pseudonymous ID, the current checklist and public library excerpts. This lowers the sensitivity
   of global routing, but legal must still confirm it under PDPA and MBSP policy.
3. **Bahasa Melayu quality is not proven** for any provider. Before choosing, run AMIRA's own set of
   application-guidance questions against the two or three shortlisted models.
4. **Models retire during the window.** Google lists Gemini 3.5 Flash and 3.1 Flash-Lite for retirement
   from May 2027. The gateway makes a swap a configuration change, but it needs a re-test.
5. **Token counts differ by model.** Real costs should be measured on real Malay prompts in staging (with
   synthetic accounts). Prompt caching can reduce input cost on all options.
6. **DPAs.** Microsoft's DPA was confirmed. AWS, Google and Anthropic DPAs were not reviewed here; legal
   should review whichever is shortlisted.
7. **Malaysian-hosted models.** YTL AI Labs (ILMU) and Gamuda (Wira-LLM) are reported in the press as
   Malaysia-hosted. No official API, pricing or data terms were found; treat them as leads for a vendor
   enquiry only.

## Sources

- AWS: [Bedrock regions](https://docs.aws.amazon.com/bedrock/latest/userguide/models-region-compatibility.html), [data retention](https://docs.aws.amazon.com/bedrock/latest/userguide/data-retention.html), [pricing](https://aws.amazon.com/bedrock/pricing/)
- Azure: [region availability](https://learn.microsoft.com/en-us/azure/foundry/foundry-models/concepts/models-sold-directly-by-azure-region-availability), [data privacy](https://learn.microsoft.com/en-us/azure/foundry/responsible-ai/openai/data-privacy), [retail price API](https://prices.azure.com/api/retail/prices)
- Google: [locations](https://cloud.google.com/vertex-ai/generative-ai/docs/learn/locations), [data residency](https://cloud.google.com/vertex-ai/generative-ai/docs/learn/data-residency), [pricing](https://cloud.google.com/vertex-ai/generative-ai/pricing), [model retirement](https://cloud.google.com/vertex-ai/generative-ai/docs/learn/model-versions)
- Anthropic: [pricing](https://platform.claude.com/docs/en/about-claude/pricing), [data residency](https://platform.claude.com/docs/en/manage-claude/data-residency), [data retention](https://platform.claude.com/docs/en/manage-claude/api-and-data-retention)
- LiteLLM: [providers](https://docs.litellm.ai/docs/providers), [JSON mode](https://docs.litellm.ai/docs/completion/json_mode)
