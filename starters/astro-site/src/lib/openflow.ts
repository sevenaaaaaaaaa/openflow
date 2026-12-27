import { createOpenFlowClient } from '../../../packages/sdk-ts/index.ts';

const baseUrl = import.meta.env?.OPENFLOW_SITE_URL || process.env.OPENFLOW_SITE_URL || 'https://nownexts.com';
const apiKey = import.meta.env?.OPENFLOW_API_KEY || process.env.OPENFLOW_API_KEY || undefined;

export const openflow = createOpenFlowClient({ baseUrl, apiKey });
export { baseUrl as OPENFLOW_SITE_URL };
