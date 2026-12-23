// LiveMuseum API — TypeScript types
// Generated from /api/v1 response shapes

// livemuseum = "scheda valorizzata": the POI has a published editorial sheet. Updated
// automatically. As a filter it can also be written "valorizzata".
export type SchedaType = 'base' | 'unlockable' | 'livemuseum' | 'community'

// user: added by a user of the app. catalog: all the others (open data, CSV, backend).
// Also a filter: /pois/search?origin=user
export type PoiOrigin = 'user' | 'catalog'

export type DayCode = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun'

export interface PoiCategory {
  id: number
  name_en: string
  name_it: string
}

export interface Badge {
  id: number
  code: string
  name: string
  category: string
  descr: string
  picture: string | null
  earned: boolean
  earned_at: string | null  // ISO 8601
  progress: number
  target: number
}

// Author of a photo or a comment, or user who liked or saved something
export interface User {
  id: number
  username: string          // "utente-{id}" for the accounts without a public username
  avatar: string | null
  badges: Badge[]           // always empty here, see /users/{id}/profile
}

// In the detail of a POI and of a photo, oldest first; the replies are in comments.
// The ones hidden by the reports are left out.
export interface UserComment {
  id: number
  kind: 'comment' | 'review'
  parent_id: number | null
  target_type: 'poi' | 'picture'
  target_id: number
  user: User | null         // null when the account no longer exists
  comment_text: string
  rating: number | null     // 1-5, only for reviews
  comment_date: string      // ISO 8601
  likes_num: number
  likes: { users: User[] }
  comments_num: number      // number of replies
  comments: UserComment[]
  reports_count: number
  is_hidden: boolean
}

export interface Picture {
  id: number
  poi_id: number
  user: User | null         // null for the catalogue images, not uploaded by a user
  picture: string
  created_at: string        // ISO 8601
  caption: string | null
  // Catalogue photos only: origin and copyright (licence, links), plain text with
  // line breaks, to show with the photo. null for the uploads of the users
  credits: string | null
  exif_lat: number | null
  exif_lng: number | null
  likes_num: number
  bookmarks_num: number
  comments_num: number      // replies included
  // Not in /pictures/list. users: the last 20
  likes: { users: User[] }
  comments: { comments: UserComment[] }
  bookmarks: { users: User[] }
}

// Place data entered in the backend (empty list when missing)
export type SocialNetwork = 'instagram' | 'facebook' | 'x' | 'youtube' | 'tiktok' | 'linkedin' | 'threads' | 'other'

export interface PoiSocialLink {
  network: SocialNetwork | null
  url: string
}

export interface PoiLink {
  label: string | null
  url: string
}

// Returned by /pois/highlights
export interface PoiSummary {
  id: number
  slug: string
  title: string
  type: string
  category_app: string
  category: PoiCategory
  schedaType: SchedaType
  origin: PoiOrigin
  city: string | null
  province: string | null
  lat: number | null
  lng: number | null
  // Public URL of the synced POI attachment when available, otherwise source image URL/fallback.
  image_url: string | null
  num_pictures: number      // Same total as the POI gallery
  num_likes: number
  num_bookmarks: number
  num_comments: number
}

// Returned by /pois/list and /pois/search (full shape, related compact)
export interface Poi {
  id: number
  id_opendata: string
  code: string
  slug: string
  type: string
  category_app: string
  schedaType: SchedaType
  origin: PoiOrigin
  title: string
  fulladdress: string | null
  address: string | null
  region: string | null
  province: string | null
  city: string | null
  zipcode: string | null
  lat: number | null
  lng: number | null
  distance: number | null   // metres from lat/lng or from the bbox centre, only on /pois/list
  category: PoiCategory
  descr: string
  // Public URL of the synced POI attachment when available, otherwise source image URL/fallback.
  image_url: string | null
  phone: string | null
  email: string | null
  website: string | null    // official website
  social_links: PoiSocialLink[]
  related_links: PoiLink[]   // "Siti correlati"
  external_links: PoiLink[]  // "Collegamenti esterni" (e.g. Wikipedia)
  services: string[]
  num_pictures: number      // Same total as the POI gallery; pictures is a preview
  num_likes: number
  num_bookmarks: number
  num_comments: number
  days_open: DayCode[]
  hours_open: string | null
  opening_hours: string | null
  tickets_info: string | null
  booking_info: string | null
  opening_days_info: string | null   // free text, e.g. "da Lunedì a Domenica"
  opening_hours_info: string | null  // free text
  guided_tour_info: string | null    // free text
  source_url: string | null
  license: string | null
  source: string | null
  source_file: string | null
  // Last change of the editorial sheet visible in the API (publish, edit while published
  // including its tags, unpublish, delete, move to another POI); null if never published. ISO 8601.
  // Compare with a cached detail to know whether to reload /pois/{id}/view.
  story_updated_at: string | null
  last_picture: Picture | null
  // First 10 photos in the detail response; the rest is in /pois/{id|slug}/pictures
  // (PoiPicturesResponse). Empty for an empty gallery. In /pois/list and /pois/search
  // at most the cover, and the users and comments below are always empty.
  pictures: Picture[]
  likes: { users: User[] }  // always empty: likes are on photos and comments
  comments: { comments: UserComment[] }
  bookmarks: { users: User[] }
}

// Returned by /pois/{id|slug}/view: the POI plus its editorial sheet
export interface PoiDetail extends Poi {
  // null when the POI has no sheet or the sheet is not published (drafts are returned
  // only when preview is true). Only in the detail.
  story: Story | null
  // true only for /pois/{id|slug}/view?preview_key=... with the right key: story can be a
  // draft (story.is_published false) and schedaType is already 'livemuseum'. With a wrong
  // key it is false and the response is the public one, not an error.
  preview: boolean
}

// Query of /pois/{id|slug}/view. preview_key comes from the URL opened by the backend
// (/places/{id}-{slug}?preview_key=...): pass it unchanged.
export interface PoiDetailQuery {
  preview_key?: string
}

// POST /pois/{id}/report
export type PoiReportReason = 'wrong_location' | 'wrong_information' | 'duplicate' | 'other'

export type PoiReportRequest =
  | { reason: Exclude<PoiReportReason, 'other'>; description?: string | null }
  | { reason: 'other'; description: string }

export interface PoiReportResponse {
  reported: true
  poi_id: number
}

// POI proposed by a user. draft: only the author sees it. pending: sent, under review.
// approved: the public POI is poi_id. rejected: see rejection_reason, can be edited and sent again.
export type PoiSubmissionStatus = 'draft' | 'pending' | 'approved' | 'rejected'

export interface PoiSubmission {
  id: number                // Id of the submission, not of a POI
  status: PoiSubmissionStatus
  title: string | null
  category: PoiCategory | null
  schedaType: SchedaType
  lat: number | null
  lng: number | null
  descr: string | null
  image_url: string | null
  fulladdress: string | null
  address: string | null
  city: string | null
  province: string | null
  region: string | null
  zipcode: string | null
  phone: string | null
  email: string | null
  website: string | null
  tickets_info: string | null
  booking_info: string | null
  source_url: string | null
  license: string | null
  poi_id: number | null
  rejection_reason: string | null  // Kept while the author edits it, cleared when sent again
  created_at: string        // ISO 8601, like the dates below
  updated_at: string
  submitted_at: string | null
  reviewed_at: string | null
}

// Body of POST /pois/submissions/create and PATCH /pois/submissions/{id}/update (everything
// is optional) and of POST /pois/create (title, category, lat and lng are required).
// category is the id or name_it from /pois/categories.
export type PoiSubmissionRequest = Partial<
  Omit<PoiSubmission, 'id' | 'status' | 'category' | 'poi_id' | 'rejection_reason' | 'created_at' | 'updated_at' | 'submitted_at' | 'reviewed_at'>
> & { category?: number | string | null }

// POST /pois/create and POST /pois/submissions/{id}/submit
export type PoiSubmitResponse =
  | { status: 'OK'; submission: PoiSubmission }
  | { status: 'DUPLICATE'; id: number; poi: Poi }
  | { status: 'KO'; errors: Record<string, string[]> }  // HTTP 422

// GET /users/my/submissions?status=draft&page=1&per_page=20 (per_page max 100)
export interface PoiSubmissionsResponse {
  data: PoiSubmission[]
  meta: PaginationMeta
}

// Editorial sheet of a POI (replaces the "Explorer" posts of the old blog)
export interface Story {
  id: number
  slug: string
  title: string
  author: string | null
  abstract: string | null          // plain text
  cover_image_url: string | null   // absolute URL
  cover_caption: string | null     // HTML
  featured_image_url: string | null // image of cards and lists; the cover when not set
  tags: StoryTag[]                 // alphabetical
  blocks: StoryBlock[]             // body, in display order
  sources: StorySource[]
  photo_sources: StorySource[]  // often just the photographer's name or account
  is_published: boolean            // false only in preview, for a draft
  published_at: string | null      // ISO 8601; null only in preview, for a draft without a date
  updated_at: string | null        // ISO 8601
}

// Source of a sheet: a link, or just a name (url null, e.g. a book or a photographer)
export interface StorySource {
  label: string | null
  url: string | null
}

// Tag of an editorial sheet (like the tags of the old blog)
export interface StoryTag {
  name: string
  slug: string
}

// Body blocks. Clients should skip unknown `type` values: new block types may be added.
export type StoryBlock =
  | StoryHeadingBlock
  | StorySubheadingBlock
  | StoryParagraphBlock
  | StoryImageBlock
  | StoryGalleryBlock
  | StoryMediaTextBlock
  | StoryQuoteBlock
  | StoryTableBlock

// Section title (h2), e.g. "Architettura"
export interface StoryHeadingBlock {
  type: 'heading'
  text: string | null
}

// Title inside a section (h3), e.g. "L'esterno"
export interface StorySubheadingBlock {
  type: 'subheading'
  text: string | null
}

export interface StoryParagraphBlock {
  type: 'paragraph'
  text: string | null  // HTML: p, strong, em, u, a, ul/ol
}

export interface StoryImageBlock {
  type: 'image'
  image_url: string | null
  size: 'small' | 'standard' | 'full'
  alt: string | null
  caption: string | null  // HTML (credits with links)
}

export interface StoryGalleryBlock {
  type: 'gallery'
  columns: 2 | 3 | 4
  caption: string | null  // HTML, caption of the whole gallery
  images: {
    image_url: string | null
    credit: string | null      // shown ON the photo (bottom), e.g. "@username"
    credit_url: string | null  // makes the credit a link, e.g. the author's Instagram profile
    caption: string | null     // HTML (may contain links), optional, shown below the photo
    alt: string | null
  }[]
}

export interface StoryMediaTextBlock {
  type: 'media_text'
  image_url: string | null
  image_position: 'left' | 'right'
  image_width: 'third' | 'half'
  alt: string | null
  caption: string | null  // HTML
  text: string | null     // HTML
}

export interface StoryQuoteBlock {
  type: 'quote'
  text: string | null
  cite: string | null
}

export interface StoryTableBlock {
  type: 'table'
  caption: string | null
  rows: {
    label: string | null
    value: string | null
  }[]
}

// Pagination meta (search / list)
export interface PaginationMeta {
  total: number
  page: number
  per_page: number
  last_page: number
  has_more: boolean
  filters?: {
    categories: string[]
    services: string[]
  }
}

// Highlights meta
export interface HighlightsMeta {
  seed: number
  scheda_type: SchedaType | 'all'
  total_pool: number
}

// Paginated responses
// GET /pois/{id|slug}/pictures?sort=recent|top&page=1&per_page=10 (per_page max 100).
// meta.total is the POI's num_pictures.
export interface PoiPicturesResponse {
  data: Picture[]
  meta: PaginationMeta
}

export interface PoiListResponse {
  data: Poi[]
  meta: PaginationMeta
}

export interface PoiHighlightsResponse {
  data: PoiSummary[]
  meta: HighlightsMeta
}

export interface PoiCategoriesResponse {
  data: (PoiCategory & { count: number })[]
}

export interface PoiServicesResponse {
  data: string[]
}
