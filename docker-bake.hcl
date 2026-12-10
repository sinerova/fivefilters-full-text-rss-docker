variable "IMAGE" {
	default = "ghcr.io/sinerova/fivefilters-full-text-rss"
}

variable "VERSION" {
	default = "3.8.6.1-hardened"
}

# The image and its source image are built together, from the same stages, so that the source
# image matches the image exactly. Push them together and keep both published.
group "default" {
	targets = ["all", "sources"]
}

target "all" {
  tags = ["${IMAGE}:latest", "${IMAGE}:${VERSION}"]
  # Published for linux/amd64 and linux/arm64. linux/arm/v7 is excluded.
  platforms = ["linux/amd64", "linux/arm64"]
}

# Source code of the binaries in "all" (GPL and LGPL). See docs/LICENSING.md, "Source code".
target "sources" {
  target = "sources"
  tags = ["${IMAGE}:latest-source", "${IMAGE}:${VERSION}-source"]
  platforms = ["linux/amd64", "linux/arm64"]
}

target "amd64" {
	tags = ["${IMAGE}:${VERSION}"]
	platforms = ["linux/amd64"]
}

target "amd64-sources" {
	target = "sources"
	tags = ["${IMAGE}:${VERSION}-source"]
	platforms = ["linux/amd64"]
}
