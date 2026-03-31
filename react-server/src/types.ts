export type ReviewStatus = "pending" | "approved" | "declined";

export interface ReviewComment {
  id: string;
  authorName: string;
  authorEmail: string;
  message: string;
  createdAt: string;
}

export interface ElementFeedback {
  selector: string;
  textPreview: string;
  elementTag: string;
  pageTitle: string;
  feedbackType: "approved" | "declined" | "change_requested";
}

export interface ChangeRequest {
  id: string;
  siteUrl: string;
  pageUrl: string;
  postId: number;
  postTitle: string;
  wpAdminEditUrl: string;
  summary: string;
  status: ReviewStatus;
  requestedBy: string;
  assignedClientEmail: string;
  createdAt: string;
  updatedAt: string;
  comments: ReviewComment[];
  elementFeedback?: ElementFeedback;
}

export interface UserRecord {
  id: string;
  email: string;
  password: string;
  displayName: string;
  role: "client" | "developer";
  siteIds: string[];
}

export interface SiteRecord {
  id: string;
  siteUrl: string;
  siteName: string;
  wordpressApiKey: string;
  createdAt: string;
  updatedAt: string;
}

export interface DatabaseShape {
  sites: SiteRecord[];
  users: UserRecord[];
  changes: ChangeRequest[];
}
